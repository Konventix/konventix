<?php

declare(strict_types=1);

namespace Konventix\Registration\Stats;

use Konventix\Platform\Sales\EventTicketTypes;
use Konventix\Registration\Models\RegistrationType;

/**
 * Registration's binding of Platform's `Sales\EventTicketTypes` (#759): the
 * event's registration types, whatever their visibility or sales window, by
 * name. Read by the explicit brand and event, so a caller in the console, which
 * has no ambient brand (ADR-0029), gets the right rows and no others.
 */
final class RegistrationEventTicketTypes implements EventTicketTypes
{
    /**
     * @return array<string, string>
     */
    public function forEvent(string $brandId, string $eventId): array
    {
        $types = [];

        RegistrationType::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->each(function (RegistrationType $type) use (&$types): void {
                $types[(string) $type->id] = (string) $type->name;
            });

        return $types;
    }
}
