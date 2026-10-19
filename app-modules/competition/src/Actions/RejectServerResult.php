<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\ReadsPendingServerReport;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The desk turns the game server's result down (spec A8): the report goes,
 * a `server_result_rejected` entry keeps what it said and the desk's note,
 * and the match is left to normal reporting. A redelivery of the same result
 * is not filed again (`History\PlayThroughs::wasFiledBefore()`).
 *
 * The desk names the report it looked at (`$reportId`); one that is not the
 * match's pending report any more is refused, so a stale tab cannot turn
 * down a result nobody saw. There is no state guard: a leftover report on a
 * match that is no longer open can still be rejected, which only tidies up
 * (the history entry lands on a dead match, harmlessly).
 */
final class RejectServerResult implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;
    use ReadsPendingServerReport;

    public function __construct(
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

    public function handle(CompetitionMatch $match, string $byUserId, string $reportId, ?string $note = null): CompetitionMatch
    {
        return DB::transaction(function () use ($match, $byUserId, $reportId, $note): CompetitionMatch {
            $this->lockMatch($match);

            $report = $this->pendingServerReport($match) ?? throw ResultSubmissionException::nothingToConfirm($match->id);

            if ($report->id !== $reportId) {
                throw ResultSubmissionException::serverResultChanged($match->id, $reportId);
            }

            $scores = $report->normalisedScores();
            $report->delete();

            $note = $note === null ? null : trim($note);

            $this->history->handle(
                $match,
                MatchHistoryKind::ServerResultRejected,
                new MatchHistoryPayload(scores: $scores, note: $note === '' ? null : $note),
                $byUserId,
            );

            return $match->refresh();
        });
    }
}
