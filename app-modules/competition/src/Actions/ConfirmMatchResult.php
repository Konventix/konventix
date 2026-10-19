<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksParticipant;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\GuardsSideMembership;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Actions\Concerns\SettlesAMatch;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * The other side agrees with what was reported (design §8.2, step 2).
 *
 * "Confirmed → `RecordMatchResult` runs with the agreed scores. The match is
 * `finished`, `MatchFinished` fires once (D-CMP-12), the bracket advances.
 * **From here only `CorrectResults` can change it.**"
 *
 * Confirming takes no scores. That is the point of it: the confirming side is
 * saying "what they wrote is right", and a form that let them re-type the
 * numbers would turn every agreement into a chance to disagree by typo. A
 * side that does *not* agree reports its own result instead, and
 * `ReportMatchResult` turns the contradiction into a dispute.
 *
 * Two refusals worth naming apart: there is nothing to confirm when nobody
 * has reported, and a side cannot confirm **its own** claim — a result is
 * agreed by the other side or it is not agreed.
 *
 * ADR-0015 step 4 (R23): `platform.authenticated`; `authorize()` holds §11's
 * rule — the user speaks only as themselves, for an entrant whose roster
 * they are on, on the brand host the match belongs to. The guards in
 * `handle()` (side of the match, mode, state, proof policy) keep their
 * German sentences.
 */
final class ConfirmMatchResult implements AuthorizesRows, AuthorizingAction
{
    use ChecksParticipant;
    use GuardsCompetitionLifecycle;
    use GuardsSideMembership;
    use ReadsArguments;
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

    public function handle(
        CompetitionMatch $match,
        Entrant $entrant,
        string $confirmedByUserId,
    ): CompetitionMatch {
        return DB::transaction(function () use ($match, $entrant, $confirmedByUserId): CompetitionMatch {
            // A competition that is over takes no result, and the match is
            // re-read under the lock: of two members of a side pressing
            // "confirm", the second finds it finished and is refused here
            // (D-CMP-12; final review, part 1, I3).
            $this->lockMatchForPlay($match);

            $competition = $this->competitionOf($match);

            $this->guardParticipantsMayReport($competition);
            $this->guardMatchIsOpenForReporting($match);
            $this->guardIsASideOf($match, $entrant);
            $this->guardIsOnTheRoster($entrant, $confirmedByUserId);

            // Only a claim by an entrant who stands in the match now. A
            // correction upstream can move a side out of a slot after it
            // reported, and confirming its claim would record a score for a
            // team that never played this pairing (final review, part 4, I1).
            $reports = MatchResultReport::withoutBrandScope()
                ->where('brand_id', $match->brand_id)
                ->where('competition_match_id', $match->id)
                ->whereIn('entrant_id', array_values($this->entrantIdsByPosition($match)))
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            if ($reports->isEmpty()) {
                throw ResultSubmissionException::nothingToConfirm($match->id);
            }

            /** @var MatchResultReport|null $theirs */
            $theirs = $reports->first(fn (MatchResultReport $report): bool => $report->entrant_id !== $entrant->id);

            if ($theirs === null) {
                throw ResultSubmissionException::cannotConfirmOwnReport($match->id, $entrant->id);
            }

            $scores = $theirs->normalisedScores();

            $this->history->handle(
                $match,
                MatchHistoryKind::Confirmed,
                new MatchHistoryPayload(entrantId: $entrant->id, scores: $scores),
                $confirmedByUserId,
            );

            return $this->settleMatch(
                $match,
                $scores,
                $this->winnerFromScores($match, $scores),
                $confirmedByUserId,
            );
        });
    }
}
