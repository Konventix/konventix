<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\ReadsPendingServerReport;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;

/**
 * The desk turns the game server's result down (spec A8): the report goes,
 * a `server_result_rejected` entry keeps what it said and the desk's note,
 * and the match is left to normal reporting. A redelivery of the same result
 * is not filed again (`FileServerResult::wasFiledBefore()`).
 */
final class RejectServerResult
{
    use GuardsCompetitionLifecycle;
    use ReadsPendingServerReport;

    public function __construct(
        private readonly RecordMatchHistory $history,
    ) {}

    public function handle(CompetitionMatch $match, string $byUserId, ?string $note = null): CompetitionMatch
    {
        return DB::transaction(function () use ($match, $byUserId, $note): CompetitionMatch {
            $this->lockMatch($match);

            $report = $this->pendingServerReport($match) ?? throw ResultSubmissionException::nothingToConfirm($match->id);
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
