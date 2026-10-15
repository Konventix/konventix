<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Models\EventSummary;

/**
 * The values the attendee list's `ticket_type` and `seat_type` filters
 * offer for one event (#103), read from what the list itself reads: the
 * registration types of the event's tickets (else their role) and the seat
 * categories named by both seat projections. Everything is joined on the
 * summary's own brand and event (`.ai/rules/app-modules-src.md`).
 */
final class AttendeeFilterOptions
{
    /**
     * @return list<string>
     */
    public function ticketTypes(EventSummary $event): array
    {
        $labels = DB::table('admissions')
            ->leftJoin('admission_registration_summaries as summary', function ($join): void {
                $join->on('summary.registration_id', '=', 'admissions.registration_id')
                    ->on('summary.brand_id', '=', 'admissions.brand_id');
            })
            ->where('admissions.brand_id', $event->brand_id)
            ->where('admissions.event_id', $event->event_id)
            ->selectRaw('distinct coalesce(summary.type_name, admissions.role) as label')
            ->orderBy('label')
            ->pluck('label');

        $types = [];

        foreach ($labels as $label) {
            if (is_string($label) && $label !== '') {
                $types[] = $label;
            }
        }

        return $types;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function seatTypes(EventSummary $event): array
    {
        $bound = DB::table('admission_seats')
            ->join('admissions', 'admissions.id', '=', 'admission_seats.admission_id')
            ->where('admissions.brand_id', $event->brand_id)
            ->where('admissions.event_id', $event->event_id)
            ->select('admission_seats.resource_type_id as id', 'admission_seats.resource_type_name as name');

        $rows = DB::table('admission_registration_seats')
            ->where('brand_id', $event->brand_id)
            ->where('event_id', $event->event_id)
            ->select('resource_type_id as id', 'resource_type_name as name')
            ->union($bound)
            ->get();

        /** @var array<string, string> $names */
        $names = [];

        foreach ($rows as $row) {
            if (is_string($row->id) && $row->id !== '' && ! isset($names[$row->id])) {
                $names[$row->id] = is_string($row->name) && $row->name !== '' ? $row->name : $row->id;
            }
        }

        asort($names);

        $types = [];

        foreach ($names as $id => $name) {
            $types[] = ['id' => $id, 'name' => $name];
        }

        return $types;
    }
}
