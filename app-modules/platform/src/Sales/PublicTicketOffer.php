<?php

declare(strict_types=1);

namespace Konventix\Platform\Sales;

use Carbon\CarbonInterface;

/**
 * One ticket type as a visitor sees it on the public event page, handed
 * across the module boundary as scalars (ADR-0004): what the LAN Party
 * Publishing document lists (D-PUB-01, #757).
 *
 * `price` is a decimal string in major units ("30.00", "0.00" for a free
 * type) exactly as the page would print it: the end price for a gross-display
 * type, the declared net amount for a net-display type or where no end price
 * could be computed. `currency` is the ISO 4217 code, null when none is known.
 * The sale window is instants; the reader words them in its own zone.
 */
final readonly class PublicTicketOffer
{
    public function __construct(
        public string $name,
        public string $price,
        public ?string $currency,
        public TicketAvailability $availability,
        public ?CarbonInterface $salesStart,
        public ?CarbonInterface $salesEnd,
    ) {}
}
