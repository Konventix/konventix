<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\Competition\ShowcaseCompetitions;
use Database\Seeders\Demo\Showcase\Competition\ShowcaseEntries;
use Database\Seeders\Demo\Showcase\Competition\ShowcaseGameCatalogue;
use Database\Seeders\Demo\Showcase\Competition\ShowcaseGameSessions;
use Database\Seeders\Demo\Showcase\Competition\ShowcasePlay;
use Database\Seeders\Demo\Showcase\Competition\ShowcaseSponsors;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;

/**
 * Slice 4 of the showcase (wave 2, #638): **Competition**, **GameOps** and
 * **Sponsoring**.
 *
 * - Brand-wide (`setUp`): the GameOps game catalogue (Counter-Strike 2 with
 *   its mode) and three static servers on `.invalid` hosts, no Spawnpoint
 *   and no TMT2 connection, so no scheduler ever reaches a real host
 *   ({@see ShowcaseGameCatalogue}); the disciplines **Counter-Strike 2**,
 *   **Rocket League** and **Zeitrennen**; four sponsors, Pixelwerk
 *   inactive, with light and dark logos ({@see ShowcaseSponsors}).
 * - `Catalogue`: each event's competitions per STORY.md, published where
 *   the stage shows them, with prizes (one sponsored), competition sponsors
 *   and the event's sponsors — the ended Rückblick keeps the inactive one
 *   (D-SPO-04) ({@see ShowcaseCompetitions}).
 * - `Entries`: teams with rosters joined by invite code, Team David, Bens
 *   Clan, an incomplete and a withdrawn team, interest; every player holds
 *   a ticket in their own name, read from what Ticketing and Admission
 *   seeded ({@see ShowcaseEntries}).
 * - `Live`: brackets drawn and played — finished on the past editions,
 *   mid-play on the live one with David's report missing, a dispute, a
 *   call to play, night pauses and the three GameOps sessions; the
 *   Turniertag's cup called off ({@see ShowcasePlay}).
 *
 * A re-run after the live edition ended (D-DEMO-03) abandons that
 * edition's open GameOps sessions first, so the new one finds the static
 * servers free; its competitions stay as the event left them.
 *
 * Nothing in `Aftermath`: every past competition is finished on the event's
 * last day, before `Close`, as the desk finishes it, and closing then finds
 * no entry still holding a ticket lock.
 *
 * Read models of other modules (Sponsoring's competition summaries,
 * Agenda's competitions, Resources' entrant overlay, GameOps' sessions)
 * are fed by the Actions' own contract events while the queue runs `sync`;
 * `competition:announce-*` is never run, because it restates every brand.
 */
final class ShowcaseCompetitionSlice implements ShowcaseSlice
{
    public function __construct(
        private readonly ShowcaseGameCatalogue $catalogue,
        private readonly ShowcaseSponsors $sponsors,
        private readonly ShowcaseCompetitions $competitions,
        private readonly ShowcaseEntries $entries,
        private readonly ShowcasePlay $play,
        private readonly ShowcaseGameSessions $sessions,
    ) {}

    public function setUp(ShowcaseContext $context): void
    {
        $this->catalogue->setUp($context);
        $this->sponsors->setUp($context);
        $this->sessions->abandonEndedEditions($context);
    }

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
    {
        match ($phase) {
            ShowcasePhase::Catalogue => $this->competitions->catalogue($event, $context),
            ShowcasePhase::Entries => $this->entries->enter($event, $context),
            ShowcasePhase::Live => $this->play->live($event, $context),
            default => null,
        };
    }

    public function finish(ShowcaseContext $context): void {}
}
