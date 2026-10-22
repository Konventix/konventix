<?php

declare(strict_types=1);

namespace Konventix\Competition\Events;

/**
 * An entry that holds a slot changed in a way none of the lifecycle events
 * says (F3d, D-RES-05): its **roster** — a member joined with the code, was
 * added, moved or removed at the desk, left, or lost their ticket
 * (D-CMP-39), and with it the state between `incomplete` and `registered`
 * that `SyncEntrantCompleteness` derives from the roster — its **team's
 * name** (`RenameTeam`), or an **undone check-in** (`UndoCheckIn`, back to
 * `registered`).
 *
 * It restates the entry whole — team, name, roster, state — so a consumer
 * upserts on `entrantId` and never needs to know which of the three it was.
 * That is also why it is not the "never mind" counterpart `EntrantCheckedIn`
 * deliberately has none of: it does not announce an undo, it says what the
 * entry is now. `at` (ISO-8601, whole seconds like every instant here) orders
 * it against `EntrantRegistered`, `EntrantCheckedIn` and `EntrantWithdrawn`
 * for a consumer that hears them out of order.
 *
 * Once per entry and change, after the commit, for every entry of the team
 * that holds a slot (`incomplete`, `registered`, `checked_in`) — a team
 * entered in two competitions announces both. Never for a withdrawn or
 * disqualified entry: `EntrantWithdrawn` was its last word. The first
 * consumer is Resources' seat overlay (`resource_competition_entrants`);
 * `competition:announce-entrants` restates every entry as `EntrantAnnounced`
 * for a read model built later.
 *
 * ULIDs and scalars only (ADR-0004).
 */
final readonly class EntrantUpdated
{
    /**
     * @param  list<string>  $memberUserIds  the roster after the change, oldest member first
     */
    public function __construct(
        public string $entrantId,
        public string $competitionId,
        public string $competitionTeamId,
        public string $eventId,
        public string $brandId,
        public string $teamName,
        public array $memberUserIds,
        public string $state,
        public string $at,
    ) {}
}
