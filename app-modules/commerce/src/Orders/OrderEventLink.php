<?php

declare(strict_types=1);

namespace Konventix\Commerce\Orders;

/**
 * Which event an order belongs to, as far as Commerce itself knows (#359,
 * ruling R3). Commerce never reads Registration or Event tables (ADR-0004):
 * the answer comes from the opaque `binding_context` bag every registration
 * line carries since ADR-0066, whose `event_id` Registration put there.
 *
 * An order is linked only when every registration line names the same
 * event. Product lines say nothing about an event and are ignored; a
 * product-only order, a multi-event cart and an order with a registration
 * line that names no event all stay unlinked (null) — they are on no event
 * list, a known limit.
 */
final class OrderEventLink
{
    /**
     * @param  iterable<array<string, mixed>|null>  $registrationLineContexts  the `binding_context` of each registration line of the order
     */
    public static function eventIdFor(iterable $registrationLineContexts): ?string
    {
        $eventIds = [];

        foreach ($registrationLineContexts as $context) {
            $eventId = $context['event_id'] ?? null;

            if (! is_string($eventId) || $eventId === '') {
                return null;
            }

            $eventIds[$eventId] = true;
        }

        return count($eventIds) === 1 ? (string) array_key_first($eventIds) : null;
    }
}
