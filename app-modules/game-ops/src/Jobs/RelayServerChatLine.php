<?php

declare(strict_types=1);

namespace Konventix\GameOps\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Konventix\GameOps\Actions\SayInCs2;
use Konventix\GameOps\Actions\SayInMinecraft;
use Konventix\GameOps\Chat\ChatLineMetrics;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Matches\SayOutcome;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use RuntimeException;
use Throwable;

/**
 * One line to say in one catalogue server over RCON (D-GOP-21, D-GOP-27,
 * #760), `tellraw` on Minecraft and `say` on CS2, the counterpart of
 * `RelayChatLine`. Carries the server id, a key for the line
 * and the sanitised line, nothing else. Encrypted, because the line is
 * somebody's words. Unique per server and key, so a line announced twice is
 * said once (a room line fans out to every server of its competition, one job
 * each).
 *
 * The module gate and the server are checked again here (the line may have
 * waited in the queue while GameOps was switched off or the server disabled).
 * A `Failed` answer is retried once after three seconds, then dropped and
 * counted. Anything the call throws is a lost chat line, never a failed job:
 * counted `failed` and reported by class only (an exception message can quote
 * the line).
 */
final class RelayServerChatLine implements ShouldBeEncrypted, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly string $serverId,
        public readonly string $lineKey,
        public readonly string $line,
    ) {
        $this->onQueue('game-ops');
    }

    public function uniqueId(): string
    {
        return $this->serverId.':'.$this->lineKey;
    }

    public function handle(ActionDispatcher $dispatcher): void
    {
        $started = hrtime(true);

        try {
            $server = StaticServer::withoutBrandScope()->find($this->serverId);

            if ($server === null
                || ! $server->is_enabled
                || ! app(ModuleGate::class)->isActiveForBrand(GameOpsServiceProvider::moduleName(), (string) $server->brand_id)) {
                ChatLineMetrics::count('out', 'skipped_not_live');

                return;
            }

            /** @var SayOutcome $outcome */
            $outcome = $dispatcher->as(Actor::system('game-ops:chat-relay'))->dispatch(
                $server->kind === ServerKind::Cs2 ? SayInCs2::class : SayInMinecraft::class,
                $server,
                $this->line,
            );
        } catch (Throwable $exception) {
            // Never the exception itself: its message can carry the line.
            report(new RuntimeException('Server chat relay failed: '.$exception::class));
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
