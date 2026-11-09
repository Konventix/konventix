<?php

declare(strict_types=1);

namespace Konventix\Platform\Sales;

/**
 * The default binding (#759): no ticket type is known. Registration binds the
 * real answer in its own provider.
 */
final class NoEventTicketTypes implements EventTicketTypes
{
    /**
     * @return array<string, string>
     */
    public function forEvent(string $brandId, string $eventId): array
    {
        return [];
    }
}
