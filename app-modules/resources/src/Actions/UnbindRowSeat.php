<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;

/**
 * Gives a row ticket's seat back to its row instead of to the hall (ADR-0090
 * point 6, design §7.1, D-RES-12): the booking bound to a ticket is released
 * and the same place is held again for the same claim **without** a ticket,
 * in one transaction — so the row never has a free place while its claim
 * stands. A holder who moves inside the row, gives the seat up, has it
 * cleared or moved by the organiser, or whose ticket is revoked, goes
 * through here.
 *
 * `resource_bookings.admission_id` is written by `HoldResourceBooking`
 * alone (`.ai/rules/seating.md`), so unbinding is a release plus a fresh hold
 * rather than an update of the column. The new booking keeps the old one's
 * interval and its state: a confirmed seat stays confirmed (the only kind a
 * ticket is ever bound to), a held one stays held without a clock.
 *
 * The claim is locked first, then the booking — the order every claim writer
 * keeps; a caller that holds both locks already loses nothing. A booking that
 * is not bound, no longer occupies its place, or belongs to no row ticket's
 * live claim is answered as it is.
 *
 * ADR-0015 step 3 (R7): an inner, system-only Action. The seat Actions call
 * it with `->handle()`; the revocation listener dispatches it as its system
 * actor.
 */
final class UnbindRowSeat implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly ReleaseResourceBooking $release,
    ) {}

    public function handle(ResourceBooking $booking, string $reason): ResourceBooking
    {
        if ($booking->admission_id === null || $booking->claim_id === null) {
            return $booking;
        }

        return DB::transaction(function () use ($booking, $reason): ResourceBooking {
            $claim = ResourceClaim::withoutBrandScope()->whereKey($booking->claim_id)->lockForUpdate()->first();
            $locked = ResourceBooking::withoutBrandScope()->whereKey($booking->getKey())->lockForUpdate()->first();

            if ($claim === null || $locked === null || ! $claim->isRowClaim() || $claim->state === ClaimState::Released
                || $locked->admission_id === null
                || ! in_array($locked->state, [BookingState::Held, BookingState::Confirmed], true)) {
                return $locked ?? $booking;
            }

            $booking = $locked;
            $wasConfirmed = $booking->state === BookingState::Confirmed;
            $place = $booking->resourceUnscoped();

            $this->release->handle($booking, BookingState::Released, $reason);

            $unbound = $this->hold->handle(
                resource: $place,
                holderType: ResourceBooking::HOLDER_REGISTRATION,
                holderId: (string) $booking->holder_id,
                startsAt: $booking->starts_at,
                endsAt: $booking->ends_at,
                quantity: 1,
                registrationId: $booking->registration_id,
                claimId: $booking->claim_id,
                admissionId: null,
                holdMinutes: 0,
            );

            return $wasConfirmed ? $this->confirm->handle($unbound) : $unbound;
        });
    }
}
