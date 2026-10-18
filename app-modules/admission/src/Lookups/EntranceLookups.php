<?php

declare(strict_types=1);

namespace Konventix\Admission\Lookups;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\Person;

/**
 * What the Einlass pages show beside their rows, read for an event the page's
 * Query has already found (addendum R12, the `AttendeeFilterOptions`
 * precedent): the event's door-check profile, every checkpoint of the event
 * for the log's filter, how much hangs off each door, and who paired which
 * device. Not reads for an actor — the event row is the authorization — so
 * these are lookups, not Queries.
 *
 * Every brand-owned read names the event's brand: the admin host reads no
 * `BrandScope` (`.ai/rules/app-modules-src.md`). `admission_people` is not
 * brand-owned.
 */
final class EntranceLookups
{
    public function profile(EventSummary $event): ?EntranceEventProfile
    {
        return EntranceEventProfile::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->where('event_id', $event->event_id)
            ->first();
    }

    /**
     * Every checkpoint of the event, the console's own included (the log's
     * filter), by name.
     *
     * @return Collection<int, Checkpoint>
     */
    public function checkpoints(EventSummary $event): Collection
    {
        return Checkpoint::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->where('event_id', $event->event_id)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Devices and check-ins per checkpoint id, for the Checkpoints tab's
     * counts and its "deletable" flag. A checkpoint without any is absent.
     *
     * @param  list<string>  $checkpointIds
     * @return array{devices: array<string, int>, checkIns: array<string, int>}
     */
    public function usage(EventSummary $event, array $checkpointIds): array
    {
        $usage = ['devices' => [], 'checkIns' => []];

        $devices = EntranceDevice::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->whereIn('checkpoint_id', $checkpointIds)
            ->selectRaw('checkpoint_id, count(*) as n')
            ->groupBy('checkpoint_id')
            ->pluck('n', 'checkpoint_id');

        foreach ($devices as $checkpointId => $count) {
            $usage['devices'][(string) $checkpointId] = (int) $count;
        }

        $checkIns = CheckIn::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->whereIn('checkpoint_id', $checkpointIds)
            ->selectRaw('checkpoint_id, count(*) as n')
            ->groupBy('checkpoint_id')
            ->pluck('n', 'checkpoint_id');

        foreach ($checkIns as $checkpointId => $count) {
            $usage['checkIns'][(string) $checkpointId] = (int) $count;
        }

        return $usage;
    }

    /**
     * Display names of the people who paired devices, by user id.
     *
     * @param  list<string>  $userIds
     * @return array<string, string|null>
     */
    public function creatorNames(array $userIds): array
    {
        $names = [];

        foreach (Person::query()->whereIn('id', $userIds)->get(['id', 'display_name']) as $person) {
            $names[(string) $person->id] = $person->display_name;
        }

        return $names;
    }
}
