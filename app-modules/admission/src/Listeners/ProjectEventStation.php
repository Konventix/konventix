<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Models\EventStation;
use Konventix\Resources\Events\StationChanged;
use LogicException;

/**
 * Feeds Admission's station read model (`admission_event_stations`, D-ADM-09,
 * #620) from Resources' `StationChanged` (ADR-0086 point 4). Registered in
 * `AdmissionServiceProvider::registerListeners()`; a door may name the
 * station of its event's plan it stands at, and Admission never reads
 * Resources' tables for it (ADR-0004).
 *
 * The event carries the station's whole standing, so this is one upsert keyed
 * by the station id — **the station id alone**, which is the row's primary
 * key: a redelivery, a `resources:replay-stations` run or a station announced
 * again under another brand or event (a replay, a copied fixture) finds the
 * row it made and never inserts a second (the #589/#605 lesson: a lookup by
 * more columns than the unique key misses a row and trips the index). The
 * payload's facts overwrite, its brand is the writer's say and wins. A
 * concurrent writer that inserts between the read and the write is met by the
 * key violation — in a savepoint, so a surrounding transaction survives it —
 * and the row it left is updated instead. A removed station keeps its row
 * with `removed` set, so a door bound to it can say "no longer on the plan".
 *
 * `brand_id` comes from the payload, never from ambient context (ADR-0010):
 * the event is dispatched after the plan's commit on the admin host, where no
 * brand resolves, and BrandScope reads nothing there.
 *
 * Core module (never gated) — no `ShortCircuitsInactiveModule`.
 */
final class ProjectEventStation
{
    public function handle(StationChanged $event): void
    {
        $row = $this->rowOf($event->stationId) ?? new EventStation;

        $this->apply($row, $event);

        if ($row->exists && ! $row->isDirty()) {
            return;
        }

        try {
            DB::transaction(static fn (): bool => $row->save());
        } catch (UniqueConstraintViolationException) {
            $raced = $this->rowOf($event->stationId)
                ?? throw new LogicException("Event station [{$event->stationId}] vanished after a unique violation.");

            $this->apply($raced, $event);
            $raced->save();
        }
    }

    private function rowOf(string $stationId): ?EventStation
    {
        return EventStation::withoutBrandScope()->whereKey($stationId)->first();
    }

    private function apply(EventStation $row, StationChanged $event): void
    {
        $row->fill([
            'event_id' => $event->eventId,
            'plan_id' => $event->planId,
            'name' => $event->name,
            'type' => $event->type,
            'active' => $event->active,
            'published' => $event->published,
            'removed' => $event->removed,
        ]);
        $row->forceFill(['id' => $event->stationId, 'brand_id' => $event->brandId]);
    }
}
