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
use Konventix\Resources\Events\ResourceBookingReleased;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Support\PlaceSeatRow;

/**
 * Gives a booking's interval back.
 *
 * The row is kept and its state changed rather than deleted: the exclusion
 * constraint is partial over `held`/`confirmed`, so a released row stops
 * blocking the slot while the record of who held it survives. Deleting would
 * free the slot too, and lose the history for no gain.
 *
 * Idempotent — releasing an already-released booking is a no-op, because a
 * cancellation arriving twice is normal (a user click plus a queued job) and
 * must not emit twice.
 *
 * Reasons are plain strings owned by the caller: `registration_cancelled`,
 * `registration_rejected`, `plan_conflict`, `repicked`, `operator_released`,
 * `expired` (design doc §4.3).
 *
 * Its event is dispatched after the outermost commit, never inside the
 * transaction (design §6.1 step 7). Callers such as
 * `ReleaseBookingsForRegistration` and `ExpireResourceHolds` set the
 * booking's own brand in context for the duration of the release so
 * downstream listeners can read it ambiently; `AfterCommit` restores that
 * brand and the actor around the delivery, after the caller's own
 * `BrandContext::withBrand()` has put the previous brand back (R13).
 *
 * ADR-0015 step 3 (R7): an inner, system-only Action. No person dispatches it on
 * its own; the seat Actions call it with `->handle()` and the listeners and
 * commands dispatch it as their named system actor.
 */
final class ReleaseResourceBooking implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(ResourceBooking $booking, BookingState $to = BookingState::Released, string $reason = 'released'): ResourceBooking
    {
        return DB::transaction(function () use ($booking, $to, $reason): ResourceBooking {
            if (! in_array($booking->state, [BookingState::Held, BookingState::Confirmed], true)) {
                return $booking;
            }

            $booking->forceFill(['state' => $to, 'hold_expires_at' => null])->save();

            $resource = $booking->resourceUnscoped();
            $type = $resource->resourceTypeUnscoped();

            $row = PlaceSeatRow::of($resource);

            $event = new ResourceBookingReleased(
                bookingId: $booking->id,
                resourceId: $booking->resource_id,
                brandId: $booking->brand_id,
                holderType: $booking->holder_type,
                holderId: $booking->holder_id,
                reason: $reason,
                releasedAt: now()->toIso8601String(),
                eventId: $type->event_id,
                resourceTypeId: $type->id,
                registrationId: $booking->registration_id,
                claimId: $booking->claim_id,
                label: $booking->label ?? $resource->label,
                ref: $resource->ref,
                admissionId: $booking->admission_id,
                resourceTypeName: $type->name,
                seatRowId: $row['id'],
                seatRowLabel: $row['label'],
            );

            // Deferred to the outermost commit (design §6.1 step 7): SavePlan
            // and the seat assignment release inside their own transaction,
            // and a listener must never see a release the caller then rolls
            // back. Without an open transaction the callback runs at once.
            // A caller such as ReleaseBookingsForRegistration sets the brand
            // for this release; AfterCommit restores it, and the actor, around
            // the delivery (R13).
            AfterCommit::dispatch($event);

            return $booking->refresh();
        });
    }
}
