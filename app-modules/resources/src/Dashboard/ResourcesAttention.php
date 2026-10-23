<?php

declare(strict_types=1);

namespace Konventix\Resources\Dashboard;

use Carbon\CarbonImmutable;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Dashboard\AttentionItem;
use Konventix\Platform\Dashboard\AttentionProvider;
use Konventix\Resources\Queries\PendingRowTicketsOverviewQuery;
use Konventix\Resources\Queries\UnpickedRowHoldersOverviewQuery;
use Konventix\Resources\Queries\UnplacedClaimsOverviewQuery;

/**
 * Resources' lines in the console dashboard's "needs attention" list (#524,
 * addendum §4): per event that has not ended, the seat claims still without
 * a place — claim rows, as the unplaced page lists them — with the age of the
 * oldest and a link to that page. An event that starts within
 * `WARN_WITHIN_DAYS` days (or is running) turns its line into a warning.
 *
 * Since 0.35.0 (#614, D-RES-13) the same item counts the row tickets' cases
 * the page's tabs list: the **tickets of a row ticket without a seat**
 * (`UnpickedRowHoldersOverviewQuery`) and the **bank transfers of row tickets
 * past their due day** (`PendingRowTicketsOverviewQuery`, the brand's own today
 * against the due day); an event whose only open case is one of these gets its
 * line too. The key stays `resources.unplaced.{event}`: one line per event.
 *
 * Grouped reads across the selected brands, never one per event. Registered at
 * boot into a singleton: everything request-bound is resolved inside `items()`.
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
        $dispatcher = app(ActionDispatcher::class)->as($actor);
        $warnFrom = CarbonImmutable::now()->addDays(self::WARN_WITHIN_DAYS);

        /** @var array<string, array{name: string, startsAt: CarbonImmutable, count: int, oldestAt: CarbonImmutable}> $events */
        $events = [];

        foreach ($dispatcher->query(UnplacedClaimsOverviewQuery::class, $brandIds)->toBase()->get() as $row) {
            $this->add($events, (string) $row->event_id, $row->event_name, (string) $row->starts_at, (int) $row->claims, CarbonImmutable::parse((string) $row->oldest_at, 'UTC'));
        }

        foreach ($dispatcher->query(UnpickedRowHoldersOverviewQuery::class, $brandIds)->toBase()->get() as $row) {
            $this->add($events, (string) $row->event_id, $row->event_name, (string) $row->starts_at, (int) $row->unpicked, CarbonImmutable::parse((string) $row->oldest_at, 'UTC'));
        }

        $days = [];

        foreach ($dispatcher->query(PendingRowTicketsOverviewQuery::class, $brandIds)->toBase()->get() as $row) {
            $brandId = (string) $row->brand_id;
            $zone = app(BrandTimezones::class)->for($brandId);
            $days[$brandId] ??= CarbonImmutable::now($zone)->toDateString();
            $dueOn = substr((string) $row->due_on, 0, 10);

            if ($dueOn >= $days[$brandId]) {
                continue;
            }

            $this->add($events, (string) $row->event_id, $row->event_name, (string) $row->starts_at, (int) $row->claims, CarbonImmutable::parse($dueOn, $zone)->startOfDay());
        }

        uasort($events, static fn (array $a, array $b): int => $a['startsAt'] <=> $b['startsAt']);

        $items = [];

        foreach ($events as $eventId => $event) {
            $items[] = new AttentionItem(
                key: "resources.unplaced.{$eventId}",
                label: __('Seat claims without a place: :event', ['event' => $event['name']]),
                count: $event['count'],
                oldestAt: $event['oldestAt'],
                url: route('admin.events.seating.unplaced', $eventId, absolute: false),
                severity: $event['startsAt']->lessThanOrEqualTo($warnFrom) ? AttentionItem::SEVERITY_WARNING : AttentionItem::SEVERITY_INFO,
            );
        }

        return $items;
    }

    /**
     * Folds one grouped row into its event's line: the counts add up, the
     * oldest case wins.
     *
     * @param  array<string, array{name: string, startsAt: CarbonImmutable, count: int, oldestAt: CarbonImmutable}>  $events
     */
    private function add(array &$events, string $eventId, mixed $eventName, string $startsAt, int $count, CarbonImmutable $oldestAt): void
    {
        $name = $eventName === null || $eventName === '' ? $eventId : (string) $eventName;

        if (! isset($events[$eventId])) {
            $events[$eventId] = [
                'name' => $name,
                'startsAt' => CarbonImmutable::parse($startsAt, 'UTC'),
                'count' => 0,
                'oldestAt' => $oldestAt,
            ];
        }

        $events[$eventId]['count'] += $count;

        if ($oldestAt->lessThan($events[$eventId]['oldestAt'])) {
            $events[$eventId]['oldestAt'] = $oldestAt;
        }
    }
}
