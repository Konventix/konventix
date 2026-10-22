<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Models\EventStation;

/**
 * Resolves an event's pickup point from Commerce's own station read model
 * (`commerce_event_stations`, ADR-0087 point 3): the stations of the event,
 * of type `pickup`, published, active and not removed. One is the pickup
 * point; none or several resolve nothing (D-COM-25 — one active pickup
 * point per event; the model allows more later, the rule does not yet).
 *
 * Resolved at read time, never stored on an order: a pickup point renamed or
 * replaced before the event moves every open pickup with it, because the
 * order binds to the event, not to the station.
 *
 * Escapes the brand scope and filters on the brand it is given — the caller
 * may be the shop, the cart, the console on the admin host or a queued mail
 * (`.ai/rules/app-modules-src.md`). Stateless.
 */
final class PickupPoints
{
    public function forEvent(string $brandId, string $eventId): PickupPointResolution
    {
        return $this->forEvents($brandId, [$eventId])[$eventId];
    }

    /**
     * An event's pickup point for the console (F5d): the event is addressed
     * by the URL and its brand is whichever of the console's brands owns the
     * stations — an event belongs to one brand, so the others find nothing.
     *
     * @param  list<string>  $brandIds  `ConsoleScope::brandIds()`
     */
    public function forEventInBrands(array $brandIds, string $eventId): PickupPointResolution
    {
        if ($brandIds === []) {
            return PickupPointResolution::none();
        }

        $rows = EventStation::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('event_id', $eventId)
            ->where('type', EventStation::TYPE_PICKUP)
            ->offered()
            ->orderBy('name')
            ->orderBy('station_id')
            ->get(['station_id', 'name']);

        $candidates = [];

        foreach ($rows as $row) {
            $candidates[] = ['stationId' => $row->station_id, 'name' => $row->name];
        }

        return new PickupPointResolution($candidates);
    }

    /**
     * One read for many events — the shop listing asks for every event its
     * `pickup_at_event` products name.
     *
     * @param  list<string>  $eventIds
     * @return array<string, PickupPointResolution> keyed by event id, every asked id present
     */
    public function forEvents(string $brandId, array $eventIds): array
    {
        $resolutions = array_fill_keys($eventIds, PickupPointResolution::none());

        if ($eventIds === []) {
            return $resolutions;
        }

        $rows = EventStation::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('event_id', array_values(array_unique($eventIds)))
            ->where('type', EventStation::TYPE_PICKUP)
            ->offered()
            ->orderBy('name')
            ->orderBy('station_id')
            ->get(['event_id', 'station_id', 'name']);

        /** @var array<string, list<array{stationId: string, name: string}>> $byEvent */
        $byEvent = [];

        foreach ($rows as $row) {
            $byEvent[$row->event_id][] = ['stationId' => $row->station_id, 'name' => $row->name];
        }

        foreach ($byEvent as $eventId => $candidates) {
            $resolutions[$eventId] = new PickupPointResolution($candidates);
        }

        return $resolutions;
    }
}
