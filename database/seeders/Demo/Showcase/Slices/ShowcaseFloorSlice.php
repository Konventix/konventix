<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\Floor\Saalplan;
use Database\Seeders\Demo\Showcase\Floor\ShowcaseCrew;
use Database\Seeders\Demo\Showcase\Floor\ShowcaseFloorPlans;
use Database\Seeders\Demo\Showcase\Floor\ShowcaseSeating;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;

/**
 * Slice 1 of the showcase (wave 2): **Resources** and **Staffing**, the
 * floor the other slices stand on. Runs first in every phase.
 *
 * What it seeds, per phase (the helpers under `Floor/` say how):
 *
 * - `Floor`: on every event the seat category "Sitzplatz" and the plan
 *   "Saalplan" ({@see Saalplan}: the Demo-Halle with blocks A–H in rows
 *   "Reihe A1" … "Reihe H2", the groups-only Clan-Bereich, single and
 *   accessible seats, the Orga-Tisch, fixtures and signs, and the stations
 *   Einlass, Infopoint, Turnierleitung, Kaffeebar and Abholung), published
 *   on every public event, unpublished on Planung (a copy of Vorverkauf's);
 *   island G blocked on Vorverkauf; saved plan views on Vorverkauf and Live
 *   ({@see ShowcaseFloorPlans}). The crew's five teams Einlass, Bar,
 *   Technik, Turnierleitung and Auf- und Abbau on every event but
 *   Ankündigung ({@see ShowcaseCrew}).
 * - `Catalogue`: the shifts across the event days, published but one
 *   (Planung keeps its teams without shifts).
 * - `Entries`: people on the shifts in every reachable state, one cancelled
 *   shift on Vorverkauf; Ben's row ticket moved to its Clan-Bereich row and
 *   named "Bens Clan" ({@see ShowcaseSeating}).
 * - `Seating`: the Orga-Tisch reserved, Ben and some of his holders seated
 *   in his row, about 60% of the single tickets seated, the rest on the
 *   "without seat" list.
 * - `Live`: a release and a give-back during the event; on the live edition
 *   Clara (Infopoint) and Hanna (Einlass) are on duty right now.
 * - `Aftermath`: the cancelled Turniertag's shifts are cancelled with it.
 *
 * Nothing is brand-wide, so `setUp()` and `finish()` write nothing. Claims,
 * tickets and holders are Ticketing's and Admission's (slices 2 and 3, which
 * run after this one in a phase): where they are missing the picks are
 * skipped with a note.
 */
final class ShowcaseFloorSlice implements ShowcaseSlice
{
    public function __construct(
        private readonly ShowcaseFloorPlans $plans,
        private readonly ShowcaseCrew $crew,
        private readonly ShowcaseSeating $seating,
    ) {}

    public function setUp(ShowcaseContext $context): void {}

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
    {
        match ($phase) {
            ShowcasePhase::Floor => $this->plans->floor($event, $context),
            ShowcasePhase::Entries => $this->seating->rowGroups($event, $context),
            ShowcasePhase::Seating => $this->seating->picks($event, $context),
            default => null,
        };

        $this->crew->seed($phase, $event, $context);
    }

    public function finish(ShowcaseContext $context): void {}
}
