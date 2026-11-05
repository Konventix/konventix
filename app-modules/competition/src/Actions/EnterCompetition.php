<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksParticipant;
use Konventix\Competition\Actions\Concerns\MaintainsTeamRoster;
use Konventix\Competition\Actions\Concerns\NotifiesRosterMembers;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Actions\Concerns\RegistersEntrants;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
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
    use RegistersEntrants;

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

            $entrant = $this->registerEntrant($competition, $team, $memberUserIds);
            $state = $entrant->state;
            $roster = $team->memberUserIds();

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
}
