<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Models\AdmissionRegistrationSeat;
use Konventix\Admission\Models\AdmissionSeat;
use Konventix\Resources\Events\ResourceBookingConfirmed;
use Konventix\Resources\Events\ResourceBookingReleased;
use Konventix\Resources\Events\ResourceBookingStanding;

/**
 * Keeps Admission's copy of which place each admission sits on (#292 §5,
 * ADR-0004): the ticket page and the PDF name the seat from here, never
 * from Resources' tables.
 *
 * The *confirmed* event, not the hold (Admission's SPEC already said so
 * for badges): a tentative booking must never reach a ticket. A booking
 * that names no admission but a registration (#103: a seat placed before the
 * ticket binding existed, a "+1 Tisch" extra) goes to
 * `admission_registration_seats`, one row per booking; an operator
 * reservation is nobody's seat here and is ignored. One row per
 * admission: a re-pick confirms a new booking after releasing the old,
 * and the upsert on `admission_id` follows whichever arrives; the release
 * only deletes when the row still points at the booking being released,
 * so a release arriving after the re-pick's confirm cannot erase the new
 * seat.
 */
final class ProjectAdmissionSeat
{
    public function handleConfirmed(ResourceBookingConfirmed $event): void
    {
        $this->project($event);
    }

    /** The backfill (`resources:replay-seats`): the same projection, off an event no counter listens to. */
    public function handleStanding(ResourceBookingStanding $event): void
    {
        $this->project($event);
    }

    public function handleReleased(ResourceBookingReleased $event): void
    {
        if ($event->admissionId === null) {
            // A registration-level booking, or an operator's: its own row, by booking.
            AdmissionRegistrationSeat::withoutBrandScope()
                ->where('brand_id', $event->brandId)
                ->where('booking_id', $event->bookingId)
                ->delete();

            return;
        }

        AdmissionSeat::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('admission_id', $event->admissionId)
            ->where('booking_id', $event->bookingId)
            ->delete();
    }

    private function project(ResourceBookingConfirmed|ResourceBookingStanding $event): void
    {
        if ($event->admissionId === null) {
            $this->projectRegistrationSeat($event);

            return;
        }

        $seat = AdmissionSeat::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('admission_id', $event->admissionId)
            ->first() ?? new AdmissionSeat(['admission_id' => $event->admissionId]);

        // brand_id from the payload, not ambient context (ADR-0010).
        $seat->forceFill([
            'brand_id' => $event->brandId,
            'booking_id' => $event->bookingId,
            'resource_type_id' => $event->resourceTypeId,
            'resource_type_name' => $event->resourceTypeName,
            'place_ref' => $event->ref,
            'place_label' => $event->ref ?? $event->label,
            'seat_row_id' => $event->seatRowId,
            'seat_row_label' => $event->seatRowLabel,
        ])->save();

        // A booking that became ticket-bound is no longer the registration's.
        AdmissionRegistrationSeat::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('booking_id', $event->bookingId)
            ->delete();
    }

    /**
     * An operator reservation names no registration and is nobody's seat
     * here; a registration's booking is one row per booking.
     */
    private function projectRegistrationSeat(ResourceBookingConfirmed|ResourceBookingStanding $event): void
    {
        if ($event->registrationId === null) {
            return;
        }

        $seat = AdmissionRegistrationSeat::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('booking_id', $event->bookingId)
            ->first() ?? new AdmissionRegistrationSeat(['booking_id' => $event->bookingId]);

        $seat->forceFill([
            'brand_id' => $event->brandId,
            'registration_id' => $event->registrationId,
            'event_id' => $event->eventId,
            'resource_type_id' => $event->resourceTypeId,
            'resource_type_name' => $event->resourceTypeName,
            'place_ref' => $event->ref,
            'place_label' => $event->ref ?? $event->label,
            'seat_row_id' => $event->seatRowId,
            'seat_row_label' => $event->seatRowLabel,
        ])->save();
    }
}
