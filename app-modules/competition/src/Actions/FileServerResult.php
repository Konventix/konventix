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
use Konventix\Competition\History\PlayThroughs;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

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
 * (`History\PlayThroughs::wasFiledBefore()`, null): a side's own report replaced it, the sides'
 * reports are disputed, or the desk rejected it — the match's timeline
 * already holds a `server_result_pending` entry with this score line and
 * winner, and filing it again would undo what the sides or the desk
 * decided. A different score line is a new result and is filed.
 *
 * "Already holds" means in the match's CURRENT play-through: a replayed
 * match (a void by an upstream correction, or a reschedule — GameOps
 * reopens its session for either, #421) starts a new one, and its result
 * is a new result even when it repeats the earlier score line and winner
 * (final review I1). The boundary is the match's latest
 * `voided_by_correction` or `rescheduled` entry.
 *
 * An inner Action (ADR-0015 step 4, R22): its outer Actions call it with
 * `->handle()`; a listener or command dispatches it as a named system actor;
 * no person may dispatch it (`SystemOnly`).
 */
final class FileServerResult implements AuthorizesRows, AuthorizingAction
{
    use GuardsCompetitionLifecycle;
    use ReadsPendingServerReport;
    use SystemOnly;

    public function __construct(
        private readonly RecordMatchHistory $history,
        private readonly PlayThroughs $playThroughs,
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

            if ($this->playThroughs->wasFiledBefore($match, $scoresByPosition, $winnerEntrantId)) {
                return null;
            }

            $report = new MatchResultReport([
                'competition_match_id' => $match->id,
                'entrant_id' => null,
                'reported_by_user_id' => null,
                'scores' => $scoresByPosition,
                'proof_media_id' => null,
                'winner_entrant_id' => $winnerEntrantId,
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
