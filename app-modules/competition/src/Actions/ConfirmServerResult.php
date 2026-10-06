<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\GuardsSideMembership;
use Konventix\Competition\Actions\Concerns\ReadsPendingServerReport;
use Konventix\Competition\Actions\Concerns\SettlesAMatch;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;

/**
 * A side agrees with what the game server reported (spec A8,
 * `sides_confirm`). Each side's confirmation is kept on the report by slot
 * position and in the history; the result is recorded — through
 * `settleMatch()`, like two agreeing claims — when every side has
 * confirmed. A second confirmation by the same side changes nothing.
 *
 * Under the match's lock, so a side's report (which removes the server
 * report), a dispute, the desk and the escalation tick all see one state:
 * a confirm that finds no server report any more is refused with "nothing
 * to confirm", one on a disputed match with "already disputed" — the desk
 * has it then. The participant rules are the confirm's own (participants
 * mode, a side of the match, on its roster).
 */
final class ConfirmServerResult
{
    use GuardsCompetitionLifecycle;
    use GuardsSideMembership;
    use ReadsPendingServerReport;
    use SettlesAMatch;

    public function __construct(
        private readonly RecordMatchHistory $history,
    ) {}

    public function handle(CompetitionMatch $match, Entrant $entrant, string $confirmedByUserId): CompetitionMatch
    {
        return DB::transaction(function () use ($match, $entrant, $confirmedByUserId): CompetitionMatch {
            $this->lockMatchForPlay($match);

            $this->guardParticipantsMayReport($this->competitionOf($match));
            $this->guardMatchIsOpenForReporting($match);
            $position = $this->guardIsASideOf($match, $entrant);
            $this->guardIsOnTheRoster($entrant, $confirmedByUserId);

            if ($match->isDisputed()) {
                throw ResultSubmissionException::alreadyDisputed($match->id);
            }

            $report = $this->pendingServerReport($match) ?? throw ResultSubmissionException::nothingToConfirm($match->id);
            $scores = $report->normalisedScores();
            $confirmed = $report->confirmedPositions();

            if (! in_array($position, $confirmed, true)) {
                $confirmed[] = $position;
                sort($confirmed);

                $report->forceFill(['confirmed_positions' => $confirmed])->save();

                $this->history->handle(
                    $match,
                    MatchHistoryKind::ServerResultConfirmed,
                    new MatchHistoryPayload(entrantId: $entrant->id, scores: $scores),
                    $confirmedByUserId,
                );
            }

            if (array_diff(array_keys($this->entrantIdsByPosition($match)), $confirmed) !== []) {
                return $match->refresh();
            }

            return $this->settleMatch($match, $scores, $this->winnerFromScores($match, $scores), $confirmedByUserId);
        });
    }
}
