<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksParticipant;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\Entrant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * "I would play this" (design §5.3).
 *
 * The gate is §5.1's — a confirmed registration for the event, or since #330
 * a ticket in one's own name (§5.1 addendum) — because the
 * list is public and its whole purpose is that people find each other: a list
 * anybody could write into would be a recruiting board for people who are not
 * coming.
 *
 * Idempotent on `(competition_id, user_id)`: someone re-submitting with a
 * different note is editing their entry, not creating a second one, which is
 * also what the unique index would insist on.
 *
 * Refused for somebody already on an entered roster — they are not looking.
 * That is the same fact `MaintainsTeamRoster::retireInterest()` enforces from
 * the other direction when a join happens.
 *
 * ADR-0015 step 4 (R23): `platform.authenticated`; `authorize()` holds §11's
 * rule. Business refusals stay in `handle()` with their German sentences.
 */
final class ExpressInterest implements AuthorizesRows, AuthorizingAction
{
    use ChecksParticipant;
    use ReadsArguments;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /** R23: a person puts only themselves on, or takes only themselves off, the interest list (§5.3). */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $competition = $this->argument($arguments, 0, 'competition');

        return $competition instanceof Competition
            && $this->onRequestBrand($competition->brand_id)
            && $this->actsAsThemselves($actor, $this->argument($arguments, 1, 'userId'));
    }

    public function handle(Competition $competition, string $userId, ?string $note = null): CompetitionInterest
    {
        return DB::transaction(function () use ($competition, $userId, $note): CompetitionInterest {
            // Only while a team can still be found (final review, part 2,
            // M4): the page 404s a draft, and nothing is left to find once
            // the competition runs or is over.
            if (! in_array($competition->status, [CompetitionStatus::Published, CompetitionStatus::SignupClosed], true)) {
                throw CompetitionEntryException::interestClosed($competition->id, $competition->status->value);
            }

            if (! EligibleRegistration::userMayEnter($competition->brand_id, $competition->event_id, $userId)) {
                throw CompetitionEntryException::noConfirmedRegistration($userId, $competition->event_id);
            }

            $teamId = $this->enteredTeamOf($competition, $userId);

            if ($teamId !== null) {
                throw CompetitionEntryException::alreadyOnTeam($userId, $teamId);
            }

            /** @var CompetitionInterest|null $existing */
            $existing = CompetitionInterest::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('competition_id', $competition->getKey())
                ->where('user_id', $userId)
                ->first();

            if ($existing !== null) {
                $existing->forceFill(['note' => $note])->save();

                return $existing;
            }

            $interest = new CompetitionInterest([
                'competition_id' => (string) $competition->getKey(),
                'user_id' => $userId,
                'note' => $note,
            ]);
            // brand_id from the competition, never ambient context (ADR-0010).
            $interest->forceFill(['brand_id' => $competition->brand_id]);
            $interest->save();

            return $interest;
        });
    }

    /**
     * The team this person already plays for in this competition, if any.
     *
     * One query however large the field: the membership row is looked up
     * among the slot-holding entrants' teams directly, rather than loading
     * each team and asking it in turn.
     */
    private function enteredTeamOf(Competition $competition, string $userId): ?string
    {
        $enteredTeamIds = Entrant::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->whereIn('state', Entrant::slotHoldingStates())
            ->select('competition_team_id');

        $teamId = CompetitionTeamMember::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('user_id', $userId)
            ->whereIn('competition_team_id', $enteredTeamIds)
            ->value('competition_team_id');

        return $teamId === null ? null : (string) $teamId;
    }
}
