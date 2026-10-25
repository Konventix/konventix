<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;

/**
 * Slice 1 of the showcase (wave 2): **Resources** and **Staffing**, the
 * floor the other slices stand on. Runs first in every phase.
 *
 * What STORY.md expects from it:
 *
 * - Demo-LAN Vorverkauf: a published seat plan with blocks/zones, single
 *   seats, rows of 10 for the "10er Reihe" row ticket, a blocked island,
 *   accessible places, the stations check-in, infopoint, tournament desk,
 *   coffee bar and pickup point (Admission binds checkpoints to them,
 *   Commerce's pickup orders need the pickup point), saved plan views, an
 *   operator reservation "Orga-Tisch"; about 60% of seat holders have
 *   picked (`Seating`). Staffing: teams, shifts open to claim, some filled,
 *   one cancelled; Clara has claimed one.
 * - Demo-LAN Live: a plan with picks; shifts in progress (Clara on duty
 *   now), released and given-back assignments.
 * - Demo-LAN Rückblick: seats picked back then (the closed-event lock shows
 *   once `Close` concluded it); staffing history.
 * - Demo-LAN Planung: an unpublished seat plan, staffing teams.
 *
 * Phases: the catalogue and plans in `Floor` (before registrations, so a
 * booth claim has something to be fulfilled against), shifts in `Floor`
 * or `Catalogue`, claims in `Entries`, seat picks in `Seating` (after
 * Competition's entries, which lock tickets). Accepted shift assignments
 * make Admission issue crew badges. The repo skill `seating-plan-authoring`
 * and `app-modules/resources/database/seeders/plans/example-160.json` help
 * with the plan.
 */
final class ShowcaseFloorSlice implements ShowcaseSlice
{
    public function setUp(ShowcaseContext $context): void {}

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void {}

    public function finish(ShowcaseContext $context): void {}
}
