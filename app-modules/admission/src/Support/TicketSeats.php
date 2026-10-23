<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Data\TicketSeatData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionRegistrationSeat;
use Konventix\Admission\Models\AdmissionSeat;

/**
 * The seat of each of some admissions as a ticket says it (ADR-0090, #615):
 * the page, the manager's list and the PDF ask here, so they agree.
 *
 * A ticket's own place (`admission_seats`) is "Reihe 3, Platz 4" or, for a
 * place in no row, the place alone. A ticket with no place of its own whose
 * registration holds places without a ticket binding in **one named row** is
 * a row ticket whose holder has not chosen: "Reihe 3 – Platz noch nicht
 * gewählt" ({@see SeatWording::singleRowOf()}). Any other ticket has no seat
 * here — the unbound places of a "+1 table" stay the attendee list's
 * business (#103), as they were.
 *
 * Reads only this module's two read models, never Resources' (ADR-0004),
 * with the brand scope escaped: the ids are ULIDs of admissions the caller
 * already found, and the PDF renders with no ambient brand.
 */
final class TicketSeats
{
    /**
     * @param  iterable<Admission>  $admissions
     * @return array<string, TicketSeatData> by admission id; a ticket without a seat is absent
     */
    public function for(iterable $admissions): array
    {
        $seats = [];

        foreach ($this->facts($admissions) as $admissionId => $fact) {
            $seats[$admissionId] = new TicketSeatData(
                bookingId: $fact['bookingId'],
                placeRef: $fact['placeRef'],
                placeLabel: $fact['placeLabel'],
                rowLabel: $fact['rowLabel'],
                wording: (string) SeatWording::of($fact['rowLabel'], $fact['placeLabel']),
            );
        }

        return $seats;
    }

    /**
     * The facts without the words: the PDF renders each page in its holder's
     * locale, so it words the seat itself, inside that window
     * ({@see SeatWording::of()}).
     *
     * @param  iterable<Admission>  $admissions
     * @return array<string, array{bookingId: string|null, placeRef: string|null, placeLabel: string|null, rowLabel: string|null}> by admission id
     */
    public function facts(iterable $admissions): array
    {
        $byId = [];

        foreach ($admissions as $admission) {
            $byId[$admission->id] = $admission;
        }

        if ($byId === []) {
            return [];
        }

        $facts = [];

        foreach (AdmissionSeat::withoutBrandScope()->whereIn('admission_id', array_keys($byId))->get() as $seat) {
            $facts[$seat->admission_id] = [
                'bookingId' => $seat->booking_id,
                'placeRef' => $seat->place_ref,
                'placeLabel' => $seat->place_label,
                'rowLabel' => $seat->seat_row_label,
            ];
        }

        $registrationIds = [];

        foreach ($byId as $admissionId => $admission) {
            if (! isset($facts[$admissionId]) && $admission->registration_id !== null) {
                $registrationIds[$admission->registration_id] = true;
            }
        }

        if ($registrationIds === []) {
            return $facts;
        }

        $unbound = AdmissionRegistrationSeat::withoutBrandScope()
            ->whereIn('registration_id', array_keys($registrationIds))
            ->get(['registration_id', 'seat_row_id', 'seat_row_label'])
            ->groupBy('registration_id');

        foreach ($byId as $admissionId => $admission) {
            if (isset($facts[$admissionId]) || $admission->registration_id === null) {
                continue;
            }

            $group = $unbound->get($admission->registration_id);
            $row = $group === null ? null : SeatWording::singleRowOf($group);

            if ($row !== null) {
                $facts[$admissionId] = ['bookingId' => null, 'placeRef' => null, 'placeLabel' => null, 'rowLabel' => $row];
            }
        }

        return $facts;
    }
}
