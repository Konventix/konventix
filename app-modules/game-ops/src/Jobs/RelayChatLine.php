<?php

declare(strict_types=1);

namespace Konventix\GameOps\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Konventix\GameOps\Actions\SayInMatch;
use Konventix\GameOps\Chat\ChatLineMetrics;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Matches\SayOutcome;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use RuntimeException;
use Throwable;

/**
 * One match-room line to say in the server (spec A4.2). Carries the session
 * id, the message id and the sanitised line — nothing else of the room.
 * Encrypted, because the line is somebody's words.
 * Unique per session and message, so a line announced twice is said once.
 *
 * The module gate is checked again here for the session's brand (the line
 * may have waited in the queue while GameOps was switched off), and the
 * session lookup is inside the same guard as the call.
 *
 * A `Failed` answer is retried once after three seconds, then dropped and
 * counted; a session that stopped being live by now is skipped. Anything
 * the call throws is a lost chat line, never a failed job and never a reason
 * to touch the session: counted `failed`, and reported by class only (an
 * exception message can quote the line).
 */
final class RelayChatLine implements ShouldBeEncrypted, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly string $sessionId,
        public readonly string $messageId,
        public readonly string $line,
    ) {
        $this->onQueue('game-ops');
    }

    public function uniqueId(): string
    {
        return $this->sessionId.':'.$this->messageId;
    }

    public function handle(ActionDispatcher $dispatcher): void
    {
        $started = hrtime(true);

        try {
            $session = MatchSession::withoutBrandScope()->find($this->sessionId);

            // The module may have been switched off for the brand since the
            // line was queued: a gated line is not said.
            if ($session === null
                || $session->state !== MatchSessionState::Live
                || ! app(ModuleGate::class)->isActiveForBrand(GameOpsServiceProvider::moduleName(), (string) $session->brand_id)) {
                ChatLineMetrics::count('out', 'skipped_not_live');

                return;
            }

            /** @var SayOutcome $outcome */
            $outcome = $dispatcher->as(Actor::system('game-ops:chat-relay'))->dispatch(SayInMatch::class, $session, $this->line);
        } catch (Throwable $exception) {
            // Never the exception itself: its message can carry the line.
            report(new RuntimeException('Chat relay failed: '.$exception::class));
            ChatLineMetrics::count('out', 'failed');

            return;
        }
        if ($outcome === SayOutcome::Sent) {
            ChatLineMetrics::count('out', 'relayed');
            ChatLineMetrics::observeRelay((hrtime(true) - $started) / 1e9);

            return;
        }

        if ($outcome === SayOutcome::Failed && $this->attempts() < $this->tries) {
            $this->release(3);

            return;
        }

        ChatLineMetrics::count('out', 'failed');
    }
}
