<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\ReadsPendingServerReport;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\ReportSource;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchResultReport;

/**
 * Files the game server's result for confirmation (spec A8: `sides_confirm`
 * and `desk_confirm`). A report with no entrant and no person, keyed by slot
 * position like every claim, and a `server_result_pending` history entry —
 * which is also the match room's system line (`MatchHistoryRecorded`).
 * `desk_confirm` files it with `escalated_at` set: it is the desk's at once.
 *
 * Under the match's lock: a match that left `scheduled`/`live` in the
 * meantime gets nothing (null; the caller notes it for the desk). One
 * game-server report per match — a redelivery returns the one there is.
 *
 * A redelivery that finds the report gone is not filed again either
 * (`wasFiledBefore()`, null): a side's own report replaced it, the sides'
 * reports are disputed, or the desk rejected it — the match's timeline
 * already holds a `server_result_pending` entry with this score line and
 * winner, and filing it again would undo what the sides or the desk
 * decided. A different score line is a new result and is filed.
 */
final class FileServerResult
{
    use GuardsCompetitionLifecycle;
    use ReadsPendingServerReport;

    public function __construct(
        private readonly RecordMatchHistory $history,
    ) {}

    /**
     * @param  array<int, int|null>  $scoresByPosition
     */
    public function handle(CompetitionMatch $match, array $scoresByPosition, ?string $winnerEntrantId, bool $toDesk): ?MatchResultReport
    {
        return DB::transaction(function () use ($match, $scoresByPosition, $winnerEntrantId, $toDesk): ?MatchResultReport {
            $this->lockMatch($match);

            if (! in_array($match->state, [MatchState::Scheduled, MatchState::Live], true)) {
                return null;
            }

            $existing = $this->pendingServerReport($match);

            if ($existing !== null) {
                return $existing;
            }

            ksort($scoresByPosition);

            if ($this->wasFiledBefore($match, $scoresByPosition, $winnerEntrantId)) {
                return null;
            }

            $report = new MatchResultReport([
                'competition_match_id' => $match->id,
                'entrant_id' => null,
                'reported_by_user_id' => null,
                'scores' => $scoresByPosition,
                'proof_media_id' => null,
            ]);

            $report->forceFill([
                'brand_id' => $match->brand_id,
                'source' => ReportSource::GameServer,
                'confirmed_positions' => [],
                'escalated_at' => $toDesk ? now() : null,
            ])->save();

            $this->history->handle(
                $match,
                MatchHistoryKind::ServerResultPending,
                new MatchHistoryPayload(scores: $scoresByPosition, winnerEntrantId: $winnerEntrantId),
            );

            return $report->refresh();
        });
    }

    /**
     * Whether the match's timeline already holds this server result — a
     * `server_result_pending` entry with the same score line and winner.
     * History rows are never removed, so the answer stays true once it is
     * true; the listener asks it too, to tell a spent redelivery (nothing to
     * do) from a match that moved on (a note for the desk).
     *
     * @param  array<int, int|null>  $scoresByPosition
     */
    public function wasFiledBefore(CompetitionMatch $match, array $scoresByPosition, ?string $winnerEntrantId): bool
    {
        ksort($scoresByPosition);

        // In SQL (Postgres jsonb): jsonb equality ignores key order, and
        // `forStorage()` leaves a null winner out of the payload.
        return MatchHistoryEntry::withoutBrandScope()
            ->where('brand_id', $match->brand_id)
            ->where('competition_match_id', $match->id)
            ->where('kind', MatchHistoryKind::ServerResultPending->value)
            ->whereRaw("(payload::jsonb -> 'scores') = ?::jsonb", [json_encode($scoresByPosition, JSON_THROW_ON_ERROR)])
            ->when(
                $winnerEntrantId === null,
                static fn ($query) => $query->whereRaw("(payload::jsonb ->> 'winnerEntrantId') IS NULL"),
                static fn ($query) => $query->whereRaw("(payload::jsonb ->> 'winnerEntrantId') = ?", [$winnerEntrantId]),
            )
            ->exists();
    }
}
