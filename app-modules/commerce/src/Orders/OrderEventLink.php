<?php

declare(strict_types=1);

namespace Konventix\Commerce\Orders;

use Konventix\Commerce\Models\RegistrationEvent;

/**
 * Which event an order belongs to, as far as Commerce itself knows (#359,
 * rulings R3 and R7). Commerce never reads Registration or Event tables
 * (ADR-0004) and never interprets the `binding_context` bag (ADR-0066
 * D-CPL-06): the answer comes from the order's registration references and
 * Commerce's own `commerce_registration_events` read model.
 *
 * An order is linked only when every registration reference resolves to the
 * same event. Since F5b (ADR-0087) a product that names an event joins the
 * vote with its own `event_id` (Commerce's own column — the product is
 * Commerce's), and a product without one abstains: "this year's shirt" links
 * its order to the edition, a generic sticker does not unlink a ticket order.
 * A product order whose products name no event, a multi-event cart and an
 * order with a registration the read model does not know all stay unlinked
 * (null) — they are on no event list, a known limit. A `pickup_at_event`
 * order is linked by `PlaceOrderFromCart` itself: its products all name the
 * one event.
 */
final class OrderEventLink
{
    /**
     * @param  iterable<string|null>  $registrationIds  the registration reference of each registration line of the order
     * @param  iterable<string|null>  $productEventIds  the `event_id` of the product behind each product line; null abstains
     */
    public static function eventIdFor(iterable $registrationIds, iterable $productEventIds = []): ?string
    {
        $ids = [];

        foreach ($registrationIds as $registrationId) {
            if (! is_string($registrationId) || $registrationId === '') {
                return null;
            }

            $ids[$registrationId] = true;
        }

        $eventIds = [];

        foreach ($productEventIds as $productEventId) {
            if (is_string($productEventId) && $productEventId !== '') {
                $eventIds[$productEventId] = true;
            }
        }

        if ($ids !== []) {
            $known = RegistrationEvent::withoutBrandScope()
                ->whereIn('registration_id', array_keys($ids))
                ->pluck('event_id', 'registration_id');

            if ($known->count() !== count($ids)) {
                return null;
            }

            foreach ($known as $eventId) {
                $eventIds[(string) $eventId] = true;
            }
        }

        return count($eventIds) === 1 ? (string) array_key_first($eventIds) : null;
    }
}
