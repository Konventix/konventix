<?php

declare(strict_types=1);

namespace Konventix\Competition\Events;

/**
 * An entry as it stands right now, restated for backfill (F3d, D-RES-05).
 * `competition:announce-entrants` emits it once for every entry of every
 * brand and every state, so that a read model built after the entries were
 * made can learn them — the first one is Resources' seat overlay
 * (`resource_competition_entrants`).
 *
 * Its own event rather than a replay of `EntrantRegistered`, for the reason
 * `CompetitionAnnounced` gives: that one is a lifecycle announcement ("this
 * team has just entered"), and the metrics count it. **Only a projection may
 * ever listen to this one.** It is not auditable.
 *
 * The payload is `EntrantUpdated`'s, with `state` any of `EntrantState`'s
 * values (a withdrawn or disqualified entry is restated too, so a consumer
 * can tell "left" from "never heard of"). `memberUserIds` is the team's
 * roster now — for an entry that left, the team may have changed since —
 * and `at` is the moment the command read the row: a live change after it
 * is newer and wins, and a run that races one can write back what it read a
 * moment earlier, which a second run heals.
 *
 * ULIDs and scalars only (ADR-0004).
 */
final readonly class EntrantAnnounced
{
    /**
     * @param  list<string>  $memberUserIds  the team's roster, oldest member first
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
