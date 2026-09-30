<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceEventProfile;

/**
 * The event-wide door checks an admission owes at its next entry (D-ENT-05,
 * spec §4.6): every `every_entry` check always, and a `first_entry` check
 * only while the admission has no standing entry — an accepted `in` that
 * counts (`CheckIn::scopeStanding`, so a cancelled entry owes the check
 * again once Slice 5 lands).
 *
 * Unlike `OwedDoorChecks` there is no per-day "answered" bookkeeping: an
 * event check is asked at the entry itself, and what was answered is a fact
 * on that row, not a state that suppresses the next question.
 *
 * Plain queries with an explicit brand: the console reads on the admin host,
 * where `BrandScope` reads nothing (`.ai/rules/app-modules-src.md`).
 */
final class OwedEventChecks
{
    /**
     * @return list<EventDoorCheckData>
     */
    public static function for(string $brandId, string $eventId, string $admissionId): array
    {
        return self::forMany($brandId, $eventId, [$admissionId])[$admissionId] ?? [];
    }

    /**
     * One profile read and, only when a `first_entry` check exists, one
     * check-in query for the whole page.
     *
     * @param  list<string>  $admissionIds
     * @return array<string, list<EventDoorCheckData>>
     */
    public static function forMany(string $brandId, string $eventId, array $admissionIds): array
    {
        $result = [];

        foreach ($admissionIds as $id) {
            $result[$id] = [];
        }

        if ($admissionIds === []) {
            return $result;
        }

        $profile = EntranceEventProfile::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->first();
        $checks = EventDoorCheckData::ofProfile($profile);

        if ($checks === []) {
            return $result;
        }

        $entered = [];

        if (array_filter($checks, static fn (EventDoorCheckData $check): bool => $check->scope === 'first_entry') !== []) {
            $entered = array_flip(CheckIn::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->whereIn('admission_id', $admissionIds)
                ->where('direction', 'in')
                ->standing()
                ->pluck('admission_id')
                ->all());
        }

        foreach ($admissionIds as $id) {
            $result[$id] = array_values(array_filter(
                $checks,
                static fn (EventDoorCheckData $check): bool => $check->scope === 'every_entry' || ! isset($entered[$id]),
            ));
        }

        return $result;
    }
}
