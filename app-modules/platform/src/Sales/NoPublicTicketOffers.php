<?php

declare(strict_types=1);

namespace Konventix\Platform\Sales;

/**
 * The default binding (D-PUB-01): no event offers a ticket anybody may be
 * told about. Registration binds the real answer in its own provider.
 */
final class NoPublicTicketOffers implements PublicTicketOffers
{
    public function forEvent(string $brandId, string $eventId): array
    {
        return [];
    }
}
