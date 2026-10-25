<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;

/**
 * Slice 3 of the showcase (wave 2): **Admission** and the event extras the
 * foundation leaves out: venue details (parking spots, loading zones,
 * opening times, pictures, via `UpdateVenue`) and the live hub layout
 * (`SaveEventHubLayout`).
 *
 * What STORY.md expects from it:
 *
 * - Demo-LAN Live: most of the ~100 registrations checked in by scans over
 *   yesterday and today, some still outside (Anna checked in); checkpoints
 *   bound to the plan's stations, devices, a door check; the hub layout
 *   set. Hanna (role Entrance Staff) sees only what the door needs.
 * - Demo-LAN Vorverkauf: Ben's row group with some holders assigned and
 *   open holder invites (`Entries`).
 * - Demo-LAN Rückblick: check-ins from back then; the closed-event lock
 *   (ADR-0092) visible once `Close` concluded it.
 * - The venues ("Demo-Halle", "Demo-Turnhalle", `$context->venues()`):
 *   parking and loading notes where the model has them.
 *
 * Phases: holders and claim links in `Entries` (they refuse once the event
 * is closed); scans in `Live`. `RecordScan` only accepts a token inside the
 * signing key's window and on an event day, so the live edition's scans
 * run on the real clock (`$context->clock()->real()`); past check-ins go
 * through `CheckInFromConsole(..., at:)`.
 */
final class ShowcaseAdmissionSlice implements ShowcaseSlice
{
    public function setUp(ShowcaseContext $context): void {}

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void {}

    public function finish(ShowcaseContext $context): void {}
}
