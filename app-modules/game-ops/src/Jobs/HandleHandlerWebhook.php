<?php

declare(strict_types=1);

namespace Konventix\GameOps\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Konventix\GameOps\Actions\RecordHandlerReport;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * One handler report, after slice 4's controller verified the session token
 * and parsed the TMT2 body with the session's sides. `$report` is
 * `HandlerReport::toArray()`: a raw TMT2 body never reaches a job payload or
 * `failed_jobs`, because a `MATCH_UPDATE` can carry the RCON password
 * (spec §8.2, "parsed report only"). A chat report still carries a SteamID, a
 * name and somebody's words, so the job is encrypted: Redis, Horizon and
 * `failed_jobs` hold ciphertext, however long a failed row stays.
 *
 * Unique per report (session, kind, `occurredAt`), so a queued `MAP_END`
 * cannot swallow the `MATCH_END` behind it. No `WithoutOverlapping`: an
 * overlap release would consume `$tries` and could fail a `MATCH_END` under
 * contention. Reports of one session serialise on the row locks and state
 * re-checks inside `RecordHandlerReport`.
 */
final class HandleHandlerWebhook implements ShouldBeEncrypted, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  array<string, mixed>  $report  `HandlerReport::toArray()`
     */
    public function __construct(
        public readonly string $sessionId,
        public readonly array $report,
    ) {
        $this->onQueue('game-ops');
    }

    public function uniqueId(): string
    {
        // Verbatim: `occurredAt` keeps its microseconds, so two reports of one
        // kind that differ only there stay distinct. Two chat lines can share
        // the millisecond TMT2 stamps, so a chat report also carries a hash
        // of what was said (spec A4.1).
        $chat = $this->report['chat'] ?? null;

        return $this->sessionId.':'.(string) $this->report['kind'].':'.(string) $this->report['occurredAt']
            .(is_array($chat) ? ':'.hash('xxh128', json_encode($chat, JSON_THROW_ON_ERROR)) : '');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20, 60];
    }

    public function handle(ActionDispatcher $dispatcher): void
    {
        $session = MatchSession::withoutBrandScope()->find($this->sessionId);

        if ($session === null) {
            return;
        }

        $dispatcher->as(Actor::system('game-ops:webhook-tmt2'))
            ->dispatch(RecordHandlerReport::class, $session, HandlerReport::ofArray($this->report));
    }
}
