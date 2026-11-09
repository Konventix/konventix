<?php

declare(strict_types=1);

namespace Konventix\Platform\Sales;

/**
 * Every ticket type of an event, sold yet or not, for a surface that is not
 * Registration's own (#759): Admission's badge rules list them so an organiser
 * can set a rule for a type before the first ticket of it exists, without
 * Admission reading Registration's tables (ADR-0004). Platform owns the
 * contract and the default; Registration binds the one implementation.
 * Scalars only across the boundary.
 *
 * The default binding (`NoEventTicketTypes`) knows no types, so an instance
 * without Registration falls back on what Admission has seen of tickets.
 */
interface EventTicketTypes
{
    /**
     * Type id => name, by name.
     *
     * @return array<string, string>
     */
    public function forEvent(string $brandId, string $eventId): array;
}
