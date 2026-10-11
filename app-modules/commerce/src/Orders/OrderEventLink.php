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
 * same event. Product lines carry no registration reference and are not
 * passed in; a product-only order, a multi-event cart and an order with a
 * registration the read model does not know all stay unlinked (null) — they
 * are on no event list, a known limit.
 */
final class OrderEventLink
{
    /**
     * @param  iterable<string|null>  $registrationIds  the registration reference of each registration line of the order
     */
    public static function eventIdFor(iterable $registrationIds): ?string
    {
        $ids = [];

        foreach ($registrationIds as $registrationId) {
            if (! is_string($registrationId) || $registrationId === '') {
                return null;
            }

            $ids[$registrationId] = true;
        }

        if ($ids === []) {
            return null;
        }

        $known = RegistrationEvent::withoutBrandScope()
            ->whereIn('registration_id', array_keys($ids))
            ->pluck('event_id', 'registration_id');

        if ($known->count() !== count($ids)) {
            return null;
        }

        $eventIds = $known->unique();

        return $eventIds->count() === 1 ? (string) $eventIds->first() : null;
    }
}
