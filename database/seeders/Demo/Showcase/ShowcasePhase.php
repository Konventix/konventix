<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

/**
 * The phases a showcase event is seeded in, in run order. The orchestrator
 * walks phase-major: every event and every slice finishes a phase before
 * the next one starts, so a slice can rely on what earlier slices wrote in
 * the same or an earlier phase (cross-slice handoffs go through the
 * database, by the fixed names in STORY.md).
 *
 * What belongs where:
 *
 * - `Floor`: the physical setup. Resource catalogue, seat plans and their
 *   stations, staffing teams.
 * - `Catalogue`: what is offered. Registration types, quotas, entry
 *   conditions, products, competitions, agenda tracks and items, sponsors
 *   on the event.
 * - `Sales`: people buying and signing up. Registrations, orders, payments,
 *   coupons, waitlists.
 * - `Entries`: what tickets lead to. Holders, competition entries, shift
 *   claims, row groups.
 * - `Seating`: seat picks and seat moves.
 * - `Live`: the event days. Check-ins, scans, matches, chat, pickups,
 *   shifts on duty, support requests from the event.
 * - `Close`: the orchestrator's alone. It concludes, archives and cancels
 *   ({@see ShowcaseSeeder::close()}); no slice is called for it.
 * - `Aftermath`: after the doors closed. After-show content, galleries,
 *   standings, awarded prizes, refunds, the retention clock.
 *
 * Under which clock a phase runs is {@see ShowcaseEvent::momentFor()}.
 */
enum ShowcasePhase: string
{
    case Floor = 'floor';
    case Catalogue = 'catalogue';
    case Sales = 'sales';
    case Entries = 'entries';
    case Seating = 'seating';
    case Live = 'live';
    case Close = 'close';
    case Aftermath = 'aftermath';

    /**
     * The phases the slices are called for, in run order: every phase but
     * `Close`. The orchestrator runs `Close` between `Live` and `Aftermath`.
     *
     * @return list<self>
     */
    public static function slicePhases(): array
    {
        return array_values(array_filter(self::cases(), fn (self $phase): bool => $phase !== self::Close));
    }
}
