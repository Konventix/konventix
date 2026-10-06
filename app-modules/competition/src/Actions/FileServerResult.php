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
}
