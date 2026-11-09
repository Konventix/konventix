<?php

declare(strict_types=1);

namespace Konventix\Admission\Doors;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Admission\Data\EntranceDeviceContextData;
use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Enums\ReentryPolicy;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\EventStation;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Support\EventCrew;

/**
 * The delta response a door device stores (ADR-0033, entrance PWA design
 * §5.2), around the entries `Queries\EntranceDeltaQuery` read: where the
 * device is, the cursor, the entries, and everything it needs to decide
 * offline — the re-entry policy, the day calendar, the polling cadence, the
 * event-wide door checks (D-ENT-05) and the crew roster for name tags
 * (D-ENT-10, the one place a device holds personal data, ADR-0033 amendment
 * of 2026-09-30). All of it filtered to the device's own brand and event.
 */
final class EntranceDeltaPayload
{
    /**
     * @param  Collection<int, EntranceDeltaEntry>  $entries
     * @return array<string, mixed>
     */
    public function of(EntranceDevice $device, Checkpoint $checkpoint, Collection $entries, int $since): array
    {
        $profile = EntranceEventProfile::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->where('event_id', $checkpoint->event_id)
            ->first();

        $summary = EventSummary::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->where('event_id', $checkpoint->event_id)
            ->first();

        return [
            ...EntranceDeviceContextData::ofDevice($device, $checkpoint, $summary, $this->stationOf($device, $checkpoint))->toArray(),
            'since' => $since,
            'next' => $entries->max('sequence') ?? $since,
            'entries' => $entries->map(fn (EntranceDeltaEntry $entry): array => [
                'admission_id' => $entry->admission_id,
                'kind' => $entry->kind,
                'payload' => $entry->payload,
            ])->all(),
            'reentry_policy' => $profile === null
                ? ReentryPolicy::Unlimited->value
                : $profile->reentry_policy->value,
            'days' => $profile === null ? [] : ($profile->days ?? []),
            'poll_seconds' => $profile === null
                ? EntranceEventProfile::DEFAULT_POLL_SECONDS
                : $profile->pollSeconds(),
            'stale_after_seconds' => $profile === null
                ? EntranceEventProfile::DEFAULT_STALE_AFTER_SECONDS
                : $profile->staleAfterSeconds(),
            'door_checks' => array_map(
                static fn (EventDoorCheckData $check): array => $check->toArray(),
                EventDoorCheckData::ofProfile($profile),
            ),
            'crew' => EventCrew::for($device->brand_id, $checkpoint->event_id),
            // Crew tickets are not held to the event days (D-CRW-01, #661), and
            // an offline door cannot tell them from the token alone.
            'crew_admissions' => EventCrew::admissionIds($device->brand_id, $checkpoint->event_id),
            // The door's own PIN lock (#657): null removes it. A door older
            // than the lock ignores the key.
            'lock' => $device->lockPayload(),
            // What the guest gets after the scan, per ticket type and for crew
            // (#759, D-BDG-24); null until the brand sets badge rules, and a
            // door older than the display ignores the key.
            'badge_handouts' => app(BadgeHandoutTable::class)->for($device->brand_id, $checkpoint->event_id),
        ];
    }

    /**
     * The station the door stands at, while it is on the plan: the checkpoint's
     * own binding, read by the station id from Admission's read model and held
     * to the device's brand and the checkpoint's event. A station that is
     * withdrawn, switched off or removed — or an id the read model never heard
     * of — reads as none, so the device shows nothing (D-ADM-09).
     */
    private function stationOf(EntranceDevice $device, Checkpoint $checkpoint): ?EventStation
    {
        if ($checkpoint->station_id === null) {
            return null;
        }

        return EventStation::withoutBrandScope()
            ->offered()
            ->where('brand_id', $device->brand_id)
            ->where('event_id', $checkpoint->event_id)
            ->whereKey($checkpoint->station_id)
            ->first();
    }
}
