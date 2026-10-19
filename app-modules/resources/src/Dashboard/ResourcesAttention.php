<?php

declare(strict_types=1);

namespace Konventix\Resources\Dashboard;

use Carbon\CarbonImmutable;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\AttentionItem;
use Konventix\Platform\Dashboard\AttentionProvider;
use Konventix\Resources\Queries\UnplacedClaimsOverviewQuery;

/**
 * Resources' lines in the console dashboard's "needs attention" list (#524,
 * addendum §4): per event that has not ended, the seat claims still without
 * a place — claim rows, as the unplaced page lists them — with the age of the
 * oldest and a link to that page. An event that starts within
 * `WARN_WITHIN_DAYS` days (or is running) turns its line into a warning.
 *
 * One grouped read across the selected brands (`UnplacedClaimsOverviewQuery`),
 * never one per event. Registered at boot into a singleton: everything
 * request-bound is resolved inside `items()`.
 */
final class ResourcesAttention implements AttentionProvider
{
    /** An event starting within this many days makes its line a warning. */
    public const int WARN_WITHIN_DAYS = 7;

    public function module(): string
    {
        return 'resources';
    }

    public function query(): string
    {
        return UnplacedClaimsOverviewQuery::class;
    }

    public function items(Actor $actor, array $brandIds): array
    {
        $rows = app(ActionDispatcher::class)->as($actor)
            ->query(UnplacedClaimsOverviewQuery::class, $brandIds)
            ->toBase()
            ->get();
        $warnFrom = CarbonImmutable::now()->addDays(self::WARN_WITHIN_DAYS);
        $items = [];

        foreach ($rows as $row) {
            $eventId = (string) $row->event_id;
            $startsAt = CarbonImmutable::parse((string) $row->starts_at, 'UTC');
            $name = $row->event_name === null || $row->event_name === '' ? $eventId : (string) $row->event_name;

            $items[] = new AttentionItem(
                key: "resources.unplaced.{$eventId}",
                label: __('Seat claims without a place: :event', ['event' => $name]),
                count: (int) $row->claims,
                oldestAt: CarbonImmutable::parse((string) $row->oldest_at, 'UTC'),
                url: route('admin.events.seating.unplaced', $eventId, absolute: false),
                severity: $startsAt->lessThanOrEqualTo($warnFrom) ? AttentionItem::SEVERITY_WARNING : AttentionItem::SEVERITY_INFO,
            );
        }

        return $items;
    }
}
