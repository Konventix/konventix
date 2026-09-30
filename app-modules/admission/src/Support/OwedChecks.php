<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Support\Collection;
use Konventix\Admission\Models\Admission;

/**
 * What the console asks at the desk (spec §4.6): the ticket's ADR-0066
 * `document_at_door` checks (`OwedDoorChecks`) followed by the event-wide
 * checks (`OwedEventChecks`), each tagged with where it comes from. The
 * attendee list, the ticket page and `CheckInFromConsole` all read this one
 * merge so the dialog and the server cannot disagree about what is owed.
 *
 * `source` is the discriminator: a type key and an event key live in
 * different namespaces, so the key alone does not say which one it is.
 *
 * @phpstan-type Owed array{key: string, label: string, documentHint: string|null, source: 'type'|'event'}
 */
final class OwedChecks
{
    /**
     * @return list<Owed>
     */
    public static function for(Admission $admission, ?string $dayId): array
    {
        return self::forMany(new Collection([$admission]), $dayId)[$admission->id] ?? [];
    }

    /**
     * Every admission handed in is a key of the result.
     *
     * @param  Collection<int, Admission>  $admissions
     * @return array<string, list<Owed>>
     */
    public static function forMany(Collection $admissions, ?string $dayId): array
    {
        $result = [];

        foreach (OwedDoorChecks::forMany($admissions, $dayId) as $id => $checks) {
            $result[$id] = array_map(
                static fn (array $check): array => $check + ['source' => 'type'],
                $checks,
            );
        }

        // One event per page in practice; grouped anyway so a mixed
        // collection stays correct.
        $groups = [];

        foreach ($admissions as $admission) {
            $groups[$admission->brand_id.'|'.$admission->event_id][] = $admission->id;
        }

        foreach ($groups as $group => $ids) {
            [$brandId, $eventId] = explode('|', $group, 2);

            foreach (OwedEventChecks::forMany($brandId, $eventId, $ids) as $id => $checks) {
                foreach ($checks as $check) {
                    $result[$id][] = ['key' => $check->key, 'label' => $check->label, 'documentHint' => null, 'source' => 'event'];
                }
            }
        }

        return $result;
    }
}
