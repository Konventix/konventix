<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\ReadsPendingServerReport;
use Konventix\Competition\Actions\Concerns\SettlesAMatch;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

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
final class ConfirmServerResultAtDesk implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;
    use ReadsPendingServerReport;
    use SettlesAMatch;

    public function __construct(
        private readonly RecordResultAtDesk $record,
        private readonly RecordMatchHistory $history,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::RecordResults;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): every row's brand inside
     * the console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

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
