<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Cart\ShopProductCache;
use Konventix\Commerce\Models\EventStation;
use Konventix\Resources\Events\StationChanged;

/**
 * Feeds Commerce's station read model (`commerce_event_stations`, ADR-0087,
 * D-COM-25) from Resources' `StationChanged` (ADR-0086 point 4). Registered
 * in `CommerceServiceProvider::registerListeners()`.
 *
 * The event carries the station's whole standing, so this is one upsert keyed
 * by `stationId` — a redelivery or a `resources:replay-stations` run changes
 * nothing, and a removed station keeps its row with `removed` set so a later
 * reader can tell "gone" from "never heard of". `brand_id` comes from the
 * payload, never from ambient context (ADR-0010): the event is dispatched
 * after the plan's commit on the admin host, where no brand resolves.
 *
 * Synchronous, like the event: a pickup point published on the console is
 * buyable the moment the request returns. It bumps the brand's shop cache
 * after the commit, because the shop's cached products say whether their
 * event has a pickup point (`ShopProductData::$pickupPointMissing`).
 *
 * Core module (never gated) — no `ShortCircuitsInactiveModule`.
 */
final class ProjectEventStation
{
    public function handle(StationChanged $event): void
    {
        $row = EventStation::withoutBrandScope()
            ->where('station_id', $event->stationId)
            ->first() ?? new EventStation;

        $row->fill([
            'station_id' => $event->stationId,
            'plan_id' => $event->planId,
            'event_id' => $event->eventId,
            'name' => $event->name,
            'type' => $event->type,
            'active' => $event->active,
            'published' => $event->published,
            'removed' => $event->removed,
        ]);
        $row->forceFill(['brand_id' => $event->brandId]);

        if (! $row->isDirty()) {
            return;
        }

        $row->save();

        ShopProductCache::bumpAfterCommit($event->brandId);
    }
}
