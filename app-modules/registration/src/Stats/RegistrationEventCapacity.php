<?php

declare(strict_types=1);

namespace Konventix\Registration\Stats;

use Konventix\Platform\Sales\EventCapacity;
use Konventix\Platform\Sales\EventCapacityFigures;
use Konventix\Registration\Models\EventSummary;

/**
 * Registration's binding of Platform's `Sales\EventCapacity` (D-EVT-16,
 * #623): how many seats of an event are taken, for the `event-hero` block's
 * capacity bar. It reads nothing of its own — it is the `ticket-stats`
 * block's default row (`mode` event, no type filter, exact numbers) over the
 * same `PublicTicketStats` snapshot, so the hero's percentage and that
 * block's "sold of total" are one calculation and can never disagree: seats
 * sold (a row ticket counts its row's seats, D-REG-28) against the seats the
 * quotas can sell at all.
 *
 * Like the `ticket-stats` block it owes the listing rule `/shop` owes
 * (`EventSummary::scopeListedPublicly()`): a draft or an unlisted event's
 * sales never reach a public page. Null — no bar — when the event is not
 * listed, has no registration types, or has no ceiling (a type that grants an
 * admission or a seat and draws on no quota, or a total of zero). A type that
 * grants neither occupies nothing and is not counted (D-REG-33).
 */
final class RegistrationEventCapacity implements EventCapacity
{
    public function __construct(private readonly PublicTicketStats $stats) {}

    public function forEvent(string $brandId, string $eventId): ?EventCapacityFigures
    {
        // `BelongsToBrand` restricts the projection to the current brand, and
        // the explicit brand keeps a caller that names another one from
        // reading it through this brand's cache scope.
        $listed = EventSummary::query()
            ->listedPublicly()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->exists();

        if (! $listed) {
            return null;
        }

        $rows = $this->stats->rows(
            $this->stats->snapshot($brandId, $eventId),
            typeIds: [],
            perType: false,
            fewLeftThreshold: 0,
            withNumbers: true,
        );

        $row = $rows[0] ?? null;

        if ($row === null || $row->total === null || $row->total < 1) {
            return null;
        }

        return new EventCapacityFigures(taken: (int) $row->sold, total: $row->total);
    }
}
