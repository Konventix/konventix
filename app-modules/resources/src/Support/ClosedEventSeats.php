<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Validation\ValidationException;
use Konventix\Resources\Models\ResourceEventWindow;

/**
 * The seats of a closed event are locked for self-service (D-RES-15,
 * ADR-0092, #622): once the event is concluded, archived or cancelled
 * (`ResourceEventWindow::isClosed()`, the projection of Event's lifecycle),
 * a buyer or holder can no longer pick or change a seat, pick or unbind a seat
 * in a row, switch rows or rename the group. The trigger is the event's state,
 * never the clock or how the event arrived.
 *
 * Only the participant paths ask — the Actions' `registrant` mode
 * (`AssignPlacesToRegistration`, `AssignPlaceToAdmission`, `MoveRowClaim`,
 * `SetRowGroupName`), each inside its own transaction after the claim's row
 * lock. **The organiser's tools and the system paths never do**: the operator
 * mode (`PlaceClaimForOperator`, `ReservePlaceForOperator`,
 * `ReleaseSeatForOperator`, `TransferResourceBooking`, `SwapRowSeats`,
 * `MoveRowClaim` as an organiser) is how a closed event is corrected, and the
 * releases on a cancellation, a refund or a revoked ticket and the expiring
 * holds must keep freeing places after the event has closed.
 *
 * A window that has not been projected yet is not closed: the Actions that need
 * one refuse for that reason on their own.
 */
final class ClosedEventSeats
{
    /**
     * The words every refusal and every read-only page uses, so the picker, the
     * row switch and the error a refused post carries never word it differently.
     */
    public static function message(): string
    {
        return __('This event is over, so its seats can no longer change.');
    }

    public static function isClosed(string $brandId, string $eventId): bool
    {
        return ResourceEventWindow::forEvent($brandId, $eventId)?->isClosed() ?? false;
    }

    /**
     * @param  string  $key  the form field the refusal is keyed on (`placeIds`, `seatRowId`, `groupName`)
     *
     * @throws ValidationException when the event is closed
     */
    public static function refuse(string $brandId, string $eventId, string $key): void
    {
        if (self::isClosed($brandId, $eventId)) {
            throw ValidationException::withMessages([$key => self::message()]);
        }
    }
}
