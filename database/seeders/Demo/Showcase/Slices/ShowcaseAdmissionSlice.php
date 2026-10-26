<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\Admission\ShowcaseAttendance;
use Database\Seeders\Demo\Showcase\Admission\ShowcaseEntrance;
use Database\Seeders\Demo\Showcase\Admission\ShowcaseEventExtras;
use Database\Seeders\Demo\Showcase\Admission\ShowcaseHolders;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;

/**
 * Slice 3 of the showcase (wave 2, SC-A2, #641): **Admission** and the event
 * extras the foundation leaves out. Every write goes through the module's
 * production Action as `admission:showcase-seed` / `event:showcase-seed`;
 * written by hand are only the badge template, which has no Action
 * ({@see ShowcaseEntrance}), and a tablet's last-seen time, which the
 * entrance API's middleware stamps ({@see ShowcaseAttendance}).
 *
 * By phase:
 *
 * - `setUp()`: the brand's entrance signing key on the real clock
 *   (`EnsureEntranceSigningKey`, a no-op when `BrandCreated` already minted
 *   one) and the venues' opening times, parking spots, loading zones and
 *   picture (`UpdateVenue`, {@see ShowcaseEventExtras::venues()}).
 * - `Catalogue`: per event the badge templates, the doors bound to the
 *   plan's stations (Floor's "Einlass", "Infopoint", "Abholung"), the paired
 *   tablets and the event-wide door checks ({@see ShowcaseEntrance}); the
 *   live hub layout of the running edition and the once-per-day re-entry of
 *   the Rückblick ({@see ShowcaseEventExtras::prepare()}).
 * - `Sales`, after Ticketing: every order's buyer is named on its first
 *   ticket ("Das ist meins", {@see ShowcaseHolders::nameBuyers()}); again in
 *   `Entries` and `Live` for tickets confirmed later (an approved crew
 *   application, a sale on site).
 * - `Entries`: the other tickets of multi-ticket orders go to members by
 *   claim link, Ben's "10er Reihe" gets five clan members and two open
 *   invitations, a take-back and a holder change ({@see ShowcaseHolders::invite()}).
 * - `Live`: tickets bought on site are named, then the door: signed-token
 *   scans over yesterday and today at the live edition (real clock), device
 *   and console check-ins with past timestamps at the Rückblick and the
 *   Archiv ({@see ShowcaseAttendance}).
 *
 * Holders and claim links must exist before `Close`: the closed-event lock
 * (ADR-0092) refuses every self-service holder change afterwards, which is
 * what the Rückblick and the Archiv then show.
 */
final class ShowcaseAdmissionSlice implements ShowcaseSlice
{
    public function __construct(
        private readonly ShowcaseEntrance $entrance,
        private readonly ShowcaseEventExtras $extras,
        private readonly ShowcaseHolders $holders,
        private readonly ShowcaseAttendance $attendance,
    ) {}

    public function setUp(ShowcaseContext $context): void
    {
        $this->entrance->ensureSigningKey($context);
        $this->extras->venues($context);
    }

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
    {
        match ($phase) {
            ShowcasePhase::Catalogue => $this->catalogue($event, $context),
            ShowcasePhase::Sales => $this->holders->nameBuyers($event, $context, ShowcasePhase::Sales),
            ShowcasePhase::Entries => $this->entries($event, $context),
            ShowcasePhase::Live => $this->live($event, $context),
            default => null,
        };
    }

    public function finish(ShowcaseContext $context): void {}

    private function catalogue(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $this->entrance->prepare($event, $context);
        $this->extras->prepare($event, $context);
    }

    /**
     * Tickets confirmed after the sale (an approved crew application) are
     * named first, then the friends are invited.
     */
    private function entries(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $this->holders->nameBuyers($event, $context, ShowcasePhase::Entries);
        $this->holders->invite($event, $context);
    }

    /**
     * Tickets sold on site in this phase (Ticketing runs first) are named
     * before the door opens, so every scanned ticket has a holder.
     */
    private function live(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $this->holders->nameBuyers($event, $context, ShowcasePhase::Live);
        $this->attendance->record($event, $context);
    }
}
