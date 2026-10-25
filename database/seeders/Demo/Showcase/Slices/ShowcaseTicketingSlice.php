<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;
use Database\Seeders\Demo\Showcase\Ticketing\TicketingAftermath;
use Database\Seeders\Demo\Showcase\Ticketing\TicketingCatalogue;
use Database\Seeders\Demo\Showcase\Ticketing\TicketingLive;
use Database\Seeders\Demo\Showcase\Ticketing\TicketingNames;
use Database\Seeders\Demo\Showcase\Ticketing\TicketingSales;
use Database\Seeders\Demo\Showcase\Ticketing\TicketingSetUp;

/**
 * Slice 2 of the showcase (wave 2, #637): **Registration** and **Commerce**.
 *
 * What it seeds, through the production Actions as `registration:showcase-seed`
 * and `commerce:showcase-seed` (names in {@see TicketingNames}):
 *
 * - `setUp` ({@see TicketingSetUp}): bank transfer with IBAN/BIC/holder, pay
 *   at the entrance and the brand's Stripe flag; the brand's commerce
 *   settings; the waiting room's settings (the feature stays off); the shop
 *   categories Getränke, Snacks, Merch; the minimum-age entry condition.
 * - `Catalogue` ({@see TicketingCatalogue}): per stage the quotas and types —
 *   Vorverkauf: Early Bird (sale over), Sitzplatz (35 €, on sale),
 *   10er Reihe (290 €, a row of ten), Besuch (free), Crew (approval),
 *   Sponsor (invitation, Rechnung), Late Bird (not yet on sale); payment
 *   methods per type; the coupons and the sponsors' tokens; merch. Live:
 *   Sitzplatz, 10er Reihe, Besuch, Crew and the drinks and snacks. Past
 *   events: Sitzplatz, Besuch, Crew. Ankündigung: not on sale yet.
 *   Planung: drafts. Turniertag: Turnierticket, Besuch.
 * - `Sales` ({@see TicketingSales}): the buyer's real path — form, cart,
 *   checkout, the orga booking the transfer — with every order state
 *   STORY.md names; Ben's rows on "Reihe B1"/"Reihe C1".
 * - `Live` ({@see TicketingLive}): the cash desk, the waiting list's offer,
 *   the pickup orders.
 * - `finish` ({@see TicketingAftermath}): the cancelled Turniertag's refunds,
 *   after the programme slice has announced the cancellation.
 *
 * Reads from the floor slice (category "Sitzplatz", rows, station
 * "Abholung") and the admission slice (named holders) by name; what is
 * missing is skipped with a note. The daily dunning and waitlist-expiry
 * schedulers run on the real clock: Emil's dunned Rechnung climbs the
 * ladder as the days pass, and the waiting-list offer runs out 48 hours
 * after the run, both as they would for real.
 */
final class ShowcaseTicketingSlice implements ShowcaseSlice
{
    public function __construct(
        private readonly TicketingSetUp $setUp,
        private readonly TicketingCatalogue $catalogue,
        private readonly TicketingSales $sales,
        private readonly TicketingLive $live,
        private readonly TicketingAftermath $aftermath,
    ) {}

    public function setUp(ShowcaseContext $context): void
    {
        $this->setUp->handle($context);
    }

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
    {
        match ($phase) {
            ShowcasePhase::Catalogue => $this->catalogue->seed($event, $context),
            ShowcasePhase::Sales => $this->sales->seed($event, $context),
            ShowcasePhase::Live => $this->live->seed($event, $context),
            default => null,
        };
    }

    public function finish(ShowcaseContext $context): void
    {
        $this->aftermath->refundCancelledEvent($context);
    }
}
