<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;

/**
 * Slice 2 of the showcase (wave 2): **Registration** and **Commerce**.
 *
 * What STORY.md expects from it:
 *
 * - Demo-LAN Vorverkauf: the registration types Early Bird (sale ended),
 *   Sitzplatz (35 €, on sale), 10er Reihe (row ticket, 290 €, rows of 10,
 *   at least 6 people), Besuch (free day visitor, no seat), Crew
 *   (approval), Sponsor (invite only, invoice), Late Bird (sale not started
 *   yet); quotas "Sitzplätze" and "10er Reihen" (50 seats); payment methods
 *   differing per type; an entry condition (minimum age with
 *   confirmation). Orders paid, waiting for a bank transfer (Emil), overdue
 *   with a dunning level, cancelled unpaid, refunded; coupons (one active,
 *   one expired, one redeemed); the brand's waiting room configured. Anna
 *   holds a paid Sitzplatz ticket, Ben bought the 10er Reihe, Frieda has
 *   nothing.
 * - Demo-LAN Live: about 100 registrations (Anna's among them); the shop
 *   with drinks and snacks, pickup orders in every state, on-site sales.
 * - Demo-LAN Rückblick and Archiv: registrations and orders from back then.
 * - Demo-LAN Ankündigung: types visible, not on sale yet.
 * - Demo-LAN Planung: draft types.
 * - Demo-Turniertag (abgesagt): about 20 registrations with paid orders,
 *   refunded in `Aftermath` (after `Close` cancelled it), one refund pending.
 * - Brand-wide (`setUp`): settlement accounts and bookkeeping settings.
 *
 * Phases: types, quotas, conditions and products in `Catalogue`;
 * registrations, orders, payments and coupons in `Sales`, spread over the
 * window for past events (`$event->spread()`); on-site sales and pickups in
 * `Live`; refunds in `Aftermath`. Past members are the oldest ones
 * (`members()` is oldest first). The daily dunning and waitlist-expiry
 * schedulers run on the real clock against backdated rows: leave nothing
 * they would turn into something else overnight. `RefundOrder` refuses
 * checked-in admissions (D-COM-15).
 */
final class ShowcaseTicketingSlice implements ShowcaseSlice
{
    public function setUp(ShowcaseContext $context): void {}

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void {}

    public function finish(ShowcaseContext $context): void {}
}
