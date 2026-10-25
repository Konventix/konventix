<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Ticketing;

/**
 * The fixed names the ticketing slice writes and the other slices read
 * (brief "Interfaces between slices"): registration types, quotas, shop
 * categories, the entry condition, the coupons, and the names it reads from
 * the floor slice. Cross-slice handoffs go through the database by these
 * names, never through values passed between slices.
 */
final class TicketingNames
{
    public const string TYPE_EARLY_BIRD = 'Early Bird';

    public const string TYPE_SEAT = 'Sitzplatz';

    public const string TYPE_ROW = '10er Reihe';

    public const string TYPE_VISIT = 'Besuch';

    public const string TYPE_CREW = 'Crew';

    public const string TYPE_SPONSOR = 'Sponsor';

    public const string TYPE_LATE_BIRD = 'Late Bird';

    /** The cancelled Turniertag sells a tournament day, not a seat. */
    public const string TYPE_TOURNAMENT = 'Turnierticket';

    public const string QUOTA_SEATS = 'Sitzplätze';

    public const string QUOTA_ROWS = '10er Reihen';

    /**
     * The quotas beside the two STORY.md names: every type that grants an
     * admission draws on one, because a type on no quota takes the ceiling
     * away from the event-hero capacity bar and the ticket-stats block
     * (Registration SPEC "ticket-stats", D-REG-26).
     */
    public const string QUOTA_VISITS = 'Tagesbesuch';

    public const string QUOTA_CREW = 'Crew';

    public const string QUOTA_SPONSORS = 'Sponsoren';

    public const string QUOTA_TOURNAMENT = 'Turnierplätze';

    public const string CATEGORY_DRINKS = 'Getränke';

    public const string CATEGORY_SNACKS = 'Snacks';

    public const string CATEGORY_MERCH = 'Merch';

    /** Brand-wide entry condition (ADR-0066): the minimum age, confirmed on the form, checked at the door. */
    public const string CONDITION_MINIMUM_AGE = 'mindestalter-16';

    public const string COUPON_ACTIVE = 'Vorverkauf 10 %';

    public const string COUPON_ACTIVE_CODE = 'DEMO10';

    public const string COUPON_EXPIRED = 'Sommerfest';

    public const string COUPON_EXPIRED_CODE = 'SOMMER5';

    public const string COUPON_REDEEMED = 'Helferdank';

    public const string SPONSOR_PERSONAL_TOKEN_LABEL = 'Hexatech GmbH';

    public const string SPONSOR_OPEN_TOKEN_LABEL = 'Sponsoren-Einladung Vorverkauf';

    /** Read from the floor slice: the seat category, the plan, the rows and the pickup station. */
    public const string FLOOR_SEAT_CATEGORY = 'Sitzplatz';

    public const string FLOOR_PICKUP_STATION = 'Abholung';

    /** Ben's row on the plan (brief "Interfaces between slices"). */
    public const string BEN_ROW_PRESALE = 'Reihe B1';

    public const string BEN_ROW_LIVE = 'Reihe C1';

    /** The cancelled event's paid order that is still waiting for its refund (STORY.md "one pending"). */
    public const int CANCELLED_PENDING_REFUNDS = 1;
}
