<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksParticipant;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\GuardsSideMembership;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Actions\Concerns\ReadsPendingServerReport;
use Konventix\Competition\Actions\Concerns\SettlesAMatch;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * A side agrees with what the game server reported (spec A8,
 * `sides_confirm`). Each side's confirmation is kept on the report as
 * `slot position => the entrant that confirmed` and in the history; the
 * result is recorded — through `settleMatch()`, like two agreeing claims —
 * when every side standing in the match now has confirmed. A second
 * confirmation by the same side changes nothing, and a confirmation given
 * by a team a correction has since moved out of the slot no longer counts
 * (fix round 1, M4).
 *
 * Only while the sides own the result: the mode in effect is
 * `sides_confirm` (a `desk_confirm` competition, or a `desk_only` one, has
 * the desk confirm) and the report has not gone to the desk yet. Once
 * escalated, the desk owns it (operator ruling, fix round 1); a side may
 * still dispute it or report its own result, which replaces it.
 *
 * Under the match's lock, so a side's report (which removes the server
 * report), a dispute, the desk and the escalation tick all see one state:
 * a confirm that finds no server report any more is refused with "nothing
 * to confirm", one on a disputed match with "already disputed" — the desk
 * has it then. The participant rules are the confirm's own (participants
 * mode, a side of the match, on its roster).
 *
 * ADR-0015 step 4 (R23): `platform.authenticated`; `authorize()` holds §11's
 * rule — the user speaks only as themselves, for an entrant whose roster
 * they are on, on the brand host the match belongs to. The guards in
 * `handle()` (side of the match, mode, state, proof policy) keep their
 * German sentences.
 */
final class ConfirmServerResult implements AuthorizesRows, AuthorizingAction
{
    use ChecksParticipant;
    use GuardsCompetitionLifecycle;
    use GuardsSideMembership;
    use ReadsArguments;
    use ReadsPendingServerReport;
    use SettlesAMatch;

    public function __construct(
        private readonly RecordMatchHistory $history,
    ) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $match = $this->argument($arguments, 0, 'match');
        $entrant = $this->argument($arguments, 1, 'entrant');

        return $match instanceof CompetitionMatch
            && $entrant instanceof Entrant
            && $entrant->brand_id === $match->brand_id
            && $this->onRequestBrand($match->brand_id)
            && $this->actsAsThemselves($actor, $this->argument($arguments, 2, 'confirmedByUserId'))
            && $this->onRosterOf($actor, $entrant);
    }

    public function handle(CompetitionMatch $match, Entrant $entrant, string $confirmedByUserId): CompetitionMatch
    {
        return DB::transaction(function () use ($match, $entrant, $confirmedByUserId): CompetitionMatch {
            $this->lockMatchForPlay($match);

            $competition = $this->competitionOf($match);

            $this->guardParticipantsMayReport($competition);
            $this->guardMatchIsOpenForReporting($match);
            $position = $this->guardIsASideOf($match, $entrant);
            $this->guardIsOnTheRoster($entrant, $confirmedByUserId);

            if ($match->isDisputed()) {
                throw ResultSubmissionException::alreadyDisputed($match->id);
            }

            $report = $this->pendingServerReport($match) ?? throw ResultSubmissionException::nothingToConfirm($match->id);

            if ($competition->gameServerResultModeInEffect() !== GameServerResultMode::SidesConfirm || $report->escalated_at !== null) {
                throw ResultSubmissionException::serverResultWithTheDesk($match->id);
            }

            $scores = $report->normalisedScores();
            $sides = $this->entrantIdsByPosition($match);
            $confirmed = $report->standingConfirmations($sides);

            if (! isset($confirmed[$position])) {
                $confirmed[$position] = $entrant->id;
                ksort($confirmed);

                $report->forceFill(['confirmed_positions' => $confirmed])->save();

                $this->history->handle(
                    $match,
                    MatchHistoryKind::ServerResultConfirmed,
                    new MatchHistoryPayload(entrantId: $entrant->id, scores: $scores),
                    $confirmedByUserId,
                );
            }

            if (array_diff(array_keys($sides), array_keys($confirmed)) !== []) {
                return $match->refresh();
            }

            return $this->settleMatch($match, $scores, $this->winnerOfServerReport($match, $report), $confirmedByUserId);
        });
    }
}
