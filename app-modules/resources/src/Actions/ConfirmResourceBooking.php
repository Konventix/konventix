<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Events\ResourceBookingConfirmed;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Support\PlaceSeatRow;
use RuntimeException;

/**
 * Turns a hold into a firm booking — the point at which other modules may
 * act on it (SPEC.md: a hold "must never reach a badge").
 *
 * An expired hold is refused rather than quietly revived: its interval may
 * already have been taken by someone else, and confirming it would either
 * violate the exclusion constraint or silently double-book in quantity mode.
 *
 * Its event is dispatched after the outermost commit, never inside the
 * transaction (design §6.1 step 7). A caller that wraps this call in
 * `BrandContext::withBrand()` — `ReservePlaceForOperator` holds and confirms
 * in one transaction — needs no such assumption: `AfterCommit` restores the
 * brand and the actor that were ambient when the event was raised around
 * the delivery (R13).
 *
 * ADR-0015 step 3 (R7): an inner, system-only Action. No person dispatches it on
 * its own; the seat Actions call it with `->handle()` and the listeners and
 * commands dispatch it as their named system actor.
 */
final class ConfirmResourceBooking implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(ResourceBooking $booking): ResourceBooking
    {
        return DB::transaction(function () use ($booking): ResourceBooking {
            if ($booking->state === BookingState::Confirmed) {
                return $booking;
            }

            if ($booking->state !== BookingState::Held) {
                throw new RuntimeException(sprintf(
                    'Booking [%s] is %s and cannot be confirmed.',
                    $booking->id,
                    $booking->state->value,
                ));
            }

            if ($booking->isExpired()) {
                throw new RuntimeException(sprintf(
                    'Booking [%s] expired at %s; its interval may already be taken.',
                    $booking->id,
                    $booking->hold_expires_at?->toIso8601String() ?? 'unknown',
                ));
            }

            $booking->forceFill([
                'state' => BookingState::Confirmed,
                'hold_expires_at' => null,
            ])->save();

            $resource = $booking->resourceUnscoped();
            $type = $resource->resourceTypeUnscoped();

            $row = PlaceSeatRow::of($resource);

            $event = new ResourceBookingConfirmed(
                bookingId: $booking->id,
                resourceId: $booking->resource_id,
                brandId: $booking->brand_id,
                holderType: $booking->holder_type,
                holderId: $booking->holder_id,
                registrationId: $booking->registration_id,
                quantity: $booking->quantity,
                startsAt: $booking->starts_at->toIso8601String(),
                endsAt: $booking->ends_at->toIso8601String(),
                confirmedAt: now()->toIso8601String(),
                eventId: $type->event_id,
                resourceTypeId: $type->id,
                claimId: $booking->claim_id,
                label: $booking->label ?? $resource->label,
                ref: $resource->ref,
                admissionId: $booking->admission_id,
                resourceTypeName: $type->name,
                seatRowId: $row['id'],
                seatRowLabel: $row['label'],
            );

            // Deferred to the outermost commit (design §6.1 step 7): a
            // listener must never see a confirmation the caller then rolls
            // back. AfterCommit restores the brand and the actor (R13).
            AfterCommit::dispatch($event);

            return $booking->refresh();
        });
    }
}
