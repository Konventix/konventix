<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * A crew member is given a seat in a category that is not a seating category
 * of the event (any more): a hand-crafted id, a category deleted meanwhile, or
 * Resources switched off for the brand. Reported as a clean validation error.
 */
final class SeatCategoryGone extends RuntimeException
{
    public static function for(string $resourceTypeId): self
    {
        return new self(sprintf('Category [%s] is not a seating category of this event.', $resourceTypeId));
    }
}
