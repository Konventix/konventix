<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;

/**
 * The name-tag list of an event (D-ENT-10): the holders of non-revoked crew
 * admissions — no registration, D-STF-01, #661 — with the display name
 * Admission's own `admission_people` read model carries. No cross-module
 * contract; a person with two crew tickets (older data) is one row.
 *
 * The one place a device receives personal data (ADR-0033 amendment): the
 * delta serves it only to a device of the same event and brand.
 */
final class EventCrew
{
    /**
     * @return list<array{user_id: string, display_name: string}>
     */
    public static function for(string $brandId, string $eventId): array
    {
        $rows = DB::table('admissions')
            ->join('admission_people as person', 'person.id', '=', 'admissions.holder_user_id')
            ->where('admissions.brand_id', $brandId)
            ->where('admissions.event_id', $eventId)
            ->whereNull('admissions.registration_id')
            ->where('admissions.state', '<>', AdmissionState::Revoked->value)
            ->whereRaw("trim(person.display_name) <> ''")
            ->select('person.id as user_id', 'person.display_name as display_name')
            ->distinct()
            ->orderBy('person.display_name')
            ->orderBy('person.id')
            ->get();

        $crew = [];

        foreach ($rows as $row) {
            $crew[] = ['user_id' => (string) $row->user_id, 'display_name' => (string) $row->display_name];
        }

        return $crew;
    }

    /**
     * The live crew tickets of the event, by admission id: what an offline door
     * needs to wave crew through outside the programme days (D-CRW-01, #661).
     * Ids only, no names.
     *
     * @return list<string>
     */
    public static function admissionIds(string $brandId, string $eventId): array
    {
        return array_values(DB::table('admissions')
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereNull('registration_id')
            ->where('state', '<>', AdmissionState::Revoked->value)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
