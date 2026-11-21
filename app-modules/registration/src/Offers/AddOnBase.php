<?php

declare(strict_types=1);

namespace Konventix\Registration\Offers;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;

/**
 * The place at an event an add-on ("+1 Tisch", #821) is an extra to: a ticket
 * in the person's own name (Platform's `TicketHolding`, answered by Admission,
 * so a ticket somebody else bought them counts), or an own registration of an
 * ordinary type of the same event that is confirmed, approved, or submitted and
 * still held in the cart — which is how a ticket and its table bought together
 * pass, the ticket being submitted first.
 *
 * One rule for both ends: `SubmitRegistration` refuses an add-on without it,
 * and `CancelPendingRegistrationForCart` takes the unpaid add-ons out of the
 * cart when the last place behind them goes (`$except`, the registration being
 * cancelled).
 */
final class AddOnBase
{
    public static function exists(string $userId, string $eventId, ?string $except = null): bool
    {
        if (app(TicketHolding::class)->holds($userId, $eventId)) {
            return true;
        }

        return Registration::withoutBrandScope()
            ->where('registrant_user_id', $userId)
            ->where('event_id', $eventId)
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except))
            ->whereHas('registrationType', fn (Builder $type) => $type->withoutGlobalScopes()->where('is_addon', false))
            ->where(function (Builder $live): void {
                $live->whereIn('status', [RegistrationStatus::Confirmed, RegistrationStatus::Approved])
                    ->orWhere(function (Builder $held): void {
                        $held->where('status', RegistrationStatus::Submitted)
                            ->where(function (Builder $hold): void {
                                $hold->whereNull('cart_hold_expires_at')->orWhere('cart_hold_expires_at', '>', now());
                            });
                    });
            })
            ->exists();
    }
}
