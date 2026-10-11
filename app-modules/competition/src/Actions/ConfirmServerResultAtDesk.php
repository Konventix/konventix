<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\ReadsPendingServerReport;
use Konventix\Competition\Actions\Concerns\SettlesAMatch;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;

/**
 * The desk takes the game server's result over (spec A8: `desk_confirm`,
 * or `sides_confirm` after the window). Recorded through
 * `RecordResultAtDesk`, so every desk rule holds — a disputed match is
 * resolved instead, a side still to come is refused — and the pending
 * report is removed by `RecordMatchResult`.
 *
 * The desk names the report it looked at (`$reportId`): one that is not the
 * match's pending report any more is refused, so a stale tab cannot record a
 * result nobody saw, and one that has not gone to the desk (`escalated_at`
 * null) is still the sides' to confirm and is refused too.
 */
final class ConfirmServerResultAtDesk
{
    use GuardsCompetitionLifecycle;
    use ReadsPendingServerReport;
    use SettlesAMatch;

    public function __construct(
        private readonly RecordResultAtDesk $record,
        private readonly RecordMatchHistory $history,
    ) {}

    public function handle(CompetitionMatch $match, string $byUserId, string $reportId): CompetitionMatch
    {
        return DB::transaction(function () use ($match, $byUserId, $reportId): CompetitionMatch {
            $this->lockMatchForPlay($match);

            if ($match->isDisputed()) {
                throw ResultSubmissionException::resolveInstead($match->id);
            }

            $report = $this->pendingServerReport($match) ?? throw ResultSubmissionException::nothingToConfirm($match->id);

            if ($report->id !== $reportId) {
                throw ResultSubmissionException::serverResultChanged($match->id, $reportId);
            }

            if ($report->escalated_at === null) {
                throw ResultSubmissionException::serverResultStillWithTheSides($match->id);
            }

            $scores = $report->normalisedScores();

            $this->history->handle($match, MatchHistoryKind::ServerResultConfirmed, new MatchHistoryPayload(scores: $scores), $byUserId);

            return $this->record->handle($match, $scores, $this->winnerOfServerReport($match, $report), $byUserId);
        });
    }
}
