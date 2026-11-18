<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Events\EntrantRegistered;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Teams\TeamNames;

/**
 * Puts a team on a competition's field: every rule of an entry except *when*
 * it may be made (design §5, D-CMP-13, D-CMP-37, D-CMP-39, D-CMP-40,
 * D-CMP-48).
 *
 * Shared by `EnterCompetition`, where the captain enters inside the signup
 * window, and `AddEntrant`, where an organizer enters a person outside it
 * (#680). The window is the one thing the two disagree on, so each asks its
 * own before calling this; what the entry then costs — the ticket in one's
 * own name, one live entry per person, the roster bound, the linked-account
 * rule, the ticket lock, the interested list and the announcement — is one
 * piece of code, so a door cannot grow a private idea of an entry. Call it
 * inside a transaction.
 *
 * Needs `MaintainsTeamRoster` (the guards and the lock) beside it.
 */
trait RegistersEntrants
{
    /**
     * @param  list<string>  $memberUserIds  see `EnterCompetition::handle()`
     */
    private function registerEntrant(Competition $competition, CompetitionTeam $team, array $memberUserIds): Entrant
    {
        // Teams are per event (D-CMP-14); one from last year's event has
        // no business in this year's bracket.
        if ($team->event_id !== $competition->event_id) {
            throw CompetitionEntryException::wrongEvent($competition->id, $team->id);
        }

        $this->guardSameTeamSize($competition, $team);
        $this->guardTeamNameFree($competition, $team);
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

        return $entrant;
    }

    /**
     * D-CMP-61 (#777): a team that holds a live slot (D-CMP-59, `liveSlotsOf()`)
     * in another competition of a **different** team size is refused, with
     * the name of that competition. `guardRosterBounds()` caps the roster at
     * the smallest of the team's contests, so such an entry would never be
     * fillable and the captain would learn it only when a teammate could not
     * join. The same team size stays allowed, and so does a team whose other
     * competitions are finished or cancelled. A slot in this very competition
     * is not a mismatch; the unique index answers that one.
     */
    private function guardSameTeamSize(Competition $competition, CompetitionTeam $team): void
    {
        $teamSize = $this->teamSizeFor($competition);

        foreach ($this->rosterBounds($team) as $otherId => $otherSize) {
            if ($otherId === (string) $competition->getKey() || $otherSize === $teamSize) {
                continue;
            }

            $name = (string) Competition::withoutBrandScope()->whereKey($otherId)->value('name');

            throw CompetitionEntryException::teamSizeMismatch(
                (string) $team->getKey(),
                (string) $competition->getKey(),
                $name,
                $otherSize,
                $teamSize,
            );
        }
    }

    /**
     * #798, D-CMP-74: team names are unique within a competition, not within
     * the event, so the check is made here, where a team takes its place, and
     * not by an index on the team. The team's own entry (a retry) is no clash.
     */
    private function guardTeamNameFree(Competition $competition, CompetitionTeam $team): void
    {
        $names = app(TeamNames::class);

        if (! $names->isTaken($competition->brand_id, (string) $competition->getKey(), $team->name, (string) $team->getKey())) {
            return;
        }

        throw CompetitionEntryException::teamNameTaken(
            (string) $competition->getKey(),
            (string) $team->getKey(),
            $team->name,
            $names->suggest($competition->brand_id, [(string) $competition->getKey()], $team->name, (string) $team->getKey()),
        );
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
