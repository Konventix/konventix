<?php

declare(strict_types=1);

namespace Konventix\Platform\Seating;

/**
 * The seating categories an event offers for picking, as the crew list needs
 * them (#803): Staffing offers "which category does this crew member sit in"
 * and may not read Resources' tables or classes (ADR-0004). Resources owns the
 * categories and binds the one implementation; scalars only cross the boundary.
 *
 * A category here is one a person picks a place in: counted per unit (a seat
 * is a row of its own), not a quantity booking such as a booth. The default
 * binding (`NoSeatCategories`) knows none, so without Resources the crew list
 * offers no seat and refuses to set one: it fails closed.
 */
interface SeatCategories
{
    /**
     * The event's pickable categories, id => name, in display order.
     *
     * @return array<string, string>
     */
    public function forEvent(string $brandId, string $eventId): array;
}
