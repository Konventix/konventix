<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksParticipant;
use Konventix\Competition\Actions\Concerns\MaintainsTeamRoster;
use Konventix\Competition\Actions\Concerns\NotifiesRosterMembers;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Events\EntrantRegistered;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\Entrant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Enters a team in a competition (D-CMP-05, D-CMP-13, D-CMP-14, design §5).
 *
 * **The entry gate is a ticket in one's own name** (D-CMP-40, amending
 * D-CMP-05 and #330): a non-revoked admission, crew included. It is asked
 * through `EligibleRegistration::userMayEnter()`, which asks Platform's
 * `TicketHolding` (ADR-0085), never another module's tables (ADR-0004). What
 * stays out is the door: whether the holder was scanned in is §6's question
 * at check-in or match start (`requires_event_check_in`), so `checked_in_at`
 * is not read here.
 *
 * **The entry locks every player's ticket** (D-CMP-37, D-CMP-39,
 * `LocksEntryTickets`): once the entrant exists, each roster member's
 * admission is put under its ULID, and a member without one refuses the
 * entry — the whole roster passes the gate, not only the members this call
 * added. The lock request leaves after the commit.
 *
 * **One person, one live entry per competition** (D-CMP-48): a roster member
 * who already plays for another team holding a slot in this competition
 * refuses the entry, named in `CompetitionEntryException::alreadyPlayingElsewhere()`.
 *
 * Every entrant is a team, including a solo player (D-CMP-13): one shape
 * means the bracket engine never branches on whether a side is a person or a
 * squad.
 *
 * **A short roster still enters** (§5.4). The entry is created `incomplete`
 * rather than refused: three players who want to run a 5v5 are exactly the
 * people the interested list exists for, and an entry that held no slot would
 * leave the organizer's fill-up at signup close with nothing to fill. `start`
 * refuses while any entrant is still `incomplete`, so the state cannot leak
 * into a bracket.
 *
 * **A roster too large is refused outright**, which is not the same question.
 * Being short is a state the design has a whole workflow for; being five
 * people in a one-player contest is not a state at all, and there are no
 * substitutes in this slice (§5.2). It is a named refusal rather than a
 * silent `registered`, because the silent version puts five member ULIDs
 * behind a side the bracket will only ever field one of.
 *
 * Double entry is stopped by a partial unique index rather than a check —
 * a double-tapped signup button is exactly the race a read-then-write loses,
 * and a bracket containing the same team twice is a tournament nobody can
 * run. The index covers `incomplete` too, or a team could enter twice while
 * short-handed and appear twice once it filled up.
 *
 * **A linked-account requirement is checked on the whole roster** (§5.6).
 * When the competition's discipline requires a linked provider, every member
 * who has not linked it is named in one refusal, whether they were on the
 * team already or were added by this call.
 *
 * `max_entrants` is checked in the transaction rather than by a constraint:
 * it is a soft limit the organizer may raise, and overshooting it by one on a
 * simultaneous double signup is a thing to fix in the console, not a
 * tournament that cannot be run.
 *
 * ADR-0015 step 4 (R23): `platform.authenticated`; `authorize()` holds §11's
 * rule. Business refusals stay in `handle()` with their German sentences.
 */
final class EnterCompetition implements AuthorizesRows, AuthorizingAction
{
    use ChecksParticipant;
    use MaintainsTeamRoster;
    use NotifiesRosterMembers;
    use ReadsArguments;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /** R23: the captain enters their own team (§5.2), at a competition of the same brand. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $competition = $this->argument($arguments, 0, 'competition');
        $team = $this->argument($arguments, 1, 'team');

        return $competition instanceof Competition
            && $team instanceof CompetitionTeam
            && $team->brand_id === $competition->brand_id
            && $this->onRequestBrand($competition->brand_id)
            && $this->captainOf($actor, $team);
    }

    /**
     * @param  list<string>  $memberUserIds  the roster entering; each must pass the gate above
     *                                       (a ticket in their own name), and anyone not yet
     *                                       on the team is put on it here. Empty means
     *                                       "whoever is already on the team".
     */
    public function handle(Competition $competition, CompetitionTeam $team, array $memberUserIds = []): Entrant
    {
        return DB::transaction(function () use ($competition, $team, $memberUserIds): Entrant {
            if (! $competition->signupIsOpen()) {
                throw CompetitionEntryException::signupClosed($competition->id);
            }

            // Teams are per event (D-CMP-14); one from last year's event has
            // no business in this year's bracket.
            if ($team->event_id !== $competition->event_id) {
                throw CompetitionEntryException::wrongEvent($competition->id, $team->id);
            }

            $this->guardParticipantLimit($competition);

            foreach ($memberUserIds as $userId) {
                if (! EligibleRegistration::userMayEnter($competition->brand_id, $competition->event_id, $userId)) {
                    throw CompetitionEntryException::noTicketInOwnName($userId, $competition->event_id);
                }

                if (! $team->hasMember($userId)) {
                    $this->addRosterMember($team, $userId);
                }
            }

            $roster = $team->memberUserIds();

            if ($roster === []) {
                throw CompetitionEntryException::emptyRoster((string) $team->getKey());
            }

            // D-CMP-48: nobody on this roster plays for another team that
            // already holds a slot here. Asked of the whole roster, not only
            // the members this call added — a team formed before the entry
            // may carry somebody who has since entered with another one.
            $this->guardNotPlayingElsewhere($competition->brand_id, [(string) $competition->getKey()], $roster, (string) $team->getKey());

            $teamSize = $this->teamSizeFor($competition);

            // A roster too *large* is refused by name rather than quietly
            // registered. `>=` alone would have read a five-person squad
            // entering a 1v1 as complete and seeded five people behind a
            // one-player side; there are no substitutes in this slice (§5.2).
            if (count($roster) > $teamSize) {
                throw CompetitionEntryException::rosterFull(
                    (string) $team->getKey(),
                    (string) $competition->getKey(),
                    $teamSize,
                    count($roster),
                );
            }

            // §5.6: everyone on the roster that enters has linked the
            // provider the discipline requires. Checked on the whole roster,
            // not only the members this call added, because a team formed
            // before the entry has not been measured against this contest.
            $this->guardRosterLinkedAccounts($competition, $roster);

            $state = count($roster) === $teamSize
                ? EntrantState::Registered
                : EntrantState::Incomplete;

            $entrant = new Entrant([
                'competition_id' => $competition->id,
                'competition_team_id' => $team->id,
                'state' => $state,
            ]);
            // brand_id from the competition, not ambient context (ADR-0010).
            $entrant->forceFill(['brand_id' => $competition->brand_id]);

            try {
                $entrant->save();
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'entrants_one_live_per_team')) {
                    throw CompetitionEntryException::alreadyEntered($competition->id, $team->id);
                }

                throw $e;
            }

            // D-CMP-39, ADR-0085: every player's ticket now rests on this
            // entry. A second live entry of one of them in this competition,
            // committed in the same instant, is refused here by the unique
            // index (D-CMP-48).
            $this->lockEntryTickets($competition, $entrant, $roster);

            // Everyone now on this roster has stopped looking for a team
            // (§5.3). Done here rather than in the roster concern because
            // until this moment the team was entered in nothing.
            CompetitionInterest::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('competition_id', $competition->id)
                ->whereIn('user_id', $roster)
                ->delete();

            $registered = new EntrantRegistered(
                entrantId: $entrant->id,
                competitionId: $competition->id,
                competitionTeamId: $team->id,
                eventId: $competition->event_id,
                brandId: $competition->brand_id,
                registeredAt: now()->toIso8601String(),
                memberUserIds: $roster,
                state: $state->value,
                teamName: $team->name,
            );

            DB::afterCommit(static function () use ($registered): void {
                event($registered);
            });

            // D-CMP-43: the moment an entry stands, its players hear it — a
            // solo player, or every member of a team that entered with a full
            // roster. An incomplete entry says nothing yet; when its roster
            // fills, `SyncEntrantCompleteness` sends the "team complete"
            // notice instead, so nobody gets both for one moment.
            if ($state === EntrantState::Registered) {
                $this->notifyRosterAfterCommit(
                    $roster,
                    $competition->brand_id,
                    'competition.entry-confirmed',
                    new EntrantNoticeData(
                        competitionName: $competition->name,
                        teamName: $team->name,
                        detail: count($roster) === 1
                            ? 'You are signed up for this tournament.'
                            : 'Your team is signed up for this tournament.',
                        url: $this->competitionUrl($competition->brand_id, $competition),
                    ),
                );
            }

            return $entrant;
        });
    }

    /**
     * An incomplete entrant holds a slot against the limit, which is what
     * makes the fill-up at signup close possible at all (§5.4).
     */
    private function guardParticipantLimit(Competition $competition): void
    {
        if ($competition->max_entrants === null) {
            return;
        }

        $held = Entrant::countSlotHolders($competition->brand_id, (string) $competition->getKey());

        if ($held >= $competition->max_entrants) {
            throw CompetitionEntryException::competitionFull($competition->id, $competition->max_entrants);
        }
    }

    private function teamSizeFor(Competition $competition): int
    {
        /** @var Discipline|null $discipline */
        $discipline = Discipline::withoutBrandScope()->whereKey($competition->discipline_id)->first();

        return max(1, $discipline->team_size ?? 1);
    }
}
