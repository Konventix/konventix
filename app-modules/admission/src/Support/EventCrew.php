<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;

/**
 * The name-tag list of an event (D-ENT-10): the holders of non-revoked crew
 * admissions — `assignment_id` set, D-STF-01 — with the display name
 * Admission's own `admission_people` read model carries. No cross-module
 * contract; a person with two assignments is one row.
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
            ->whereNotNull('admissions.assignment_id')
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
}
