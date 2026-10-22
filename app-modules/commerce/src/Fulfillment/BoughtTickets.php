<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\IssuedAdmission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;

/**
 * "You bought a ticket for this event" — from Commerce's own rows, for the
 * refusal of a pickup order that finds the buyer holding no ticket in their
 * own name (F5c follow-up, D-PLT-23): a paid order of this payer for the
 * event, whose registration still has an admission issued
 * (`commerce_issued_admissions`, emptied when an admission is revoked). The
 * ticket exists and is the buyer's to manage, yet `TicketHolding` did not
 * find it in their name — it is unassigned or assigned to someone else — so
 * the refusal can say "assign it to yourself" instead of "you have no
 * ticket". Commerce does not know who holds the admission (it keeps no holder,
 * ADR-0087 point 2); the question is only asked when `TicketHolding` already
 * answered no, on the refusal path, so it costs the happy path nothing.
 *
 * Escapes the brand scope and filters on the brand it is given. Stateless.
 */
final class BoughtTickets
{
    public function forEvent(string $brandId, string $payerUserId, string $eventId): bool
    {
        $registrations = IssuedAdmission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->select('registration_id');

        $orders = Order::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('payer_user_id', $payerUserId)
            ->where('event_id', $eventId)
            ->where('status', OrderStatus::Paid->value);

        // A cart order carries a registration line, a direct one settles the
        // registration itself.
        return (clone $orders)
            ->where('settles_type', 'registration')
            ->whereIn('settles_id', $registrations)
            ->exists()
            || OrderLine::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('settles_kind', CartLineKind::Registration->value)
                ->whereIn('settles_ref', $registrations)
                ->whereIn('order_id', (clone $orders)->select('id'))
                ->exists();
    }
}
