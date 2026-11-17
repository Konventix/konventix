<?php

declare(strict_types=1);

namespace Konventix\GameOps\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\BrandConnections;

/**
 * Stops a TMT2 match (spec §6.5): when the desk records or cancels a match
 * that TMT2 still runs, or when a job created a match for a session that
 * moved on. Queued, never inside the Action's transaction or the desk's
 * request; retried while TMT2 is unreachable. Carries TMT2's opaque match id,
 * which is not a secret.
 */
final class AbortHandlerMatch implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $sessionId,
        public readonly string $handlerMatchId,
    ) {
        $this->onQueue('game-ops');
    }

    public function uniqueId(): string
    {
        return $this->sessionId.':'.$this->handlerMatchId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20, 60];
    }

    public function handle(MatchHandlerResolver $handlers): void
    {
        $session = MatchSession::withoutBrandScope()->find($this->sessionId);
        $handler = $session === null ? null : $handlers->forSession($session);
        $connection = $session === null || $handler === null ? null : BrandConnections::of($session->brand_id, $handler->connectionKind());

        if ($session === null || $connection === null) {
            return;
        }

        try {
            $handler->abort($connection, $this->handlerMatchId);
        } catch (HandlerRejected $exception) {
            Log::warning('GameOps could not stop a TMT2 match.', ['match_session_id' => $session->id, 'problem' => $exception->getMessage()]);
        }
    }
}
