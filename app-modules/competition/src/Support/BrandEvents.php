<?php

declare(strict_types=1);

namespace Konventix\Competition\Support;

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Operators\ConsoleEventSources;

/**
 * Whether an event is one a brand's competition may point at: the console's
 * rule, asked once for the console form and the token API alike.
 *
 * The event has to be one Platform's `ConsoleEventSources` knows for that
 * brand — the source the console's picker is rendered from; the module that
 * owns events registers it, so this module never reads Event's tables
 * (ADR-0004). It leaves archived events out, as the picker does. A brand
 * mismatch is the same refusal: another brand's event is not one of this
 * brand's.
 */
final readonly class BrandEvents
{
    public function __construct(private ConsoleEventSources $sources) {}

    /**
     * @throws ValidationException `eventId`
     */
    public function ensureKnown(string $brandId, string $eventId): void
    {
        $known = collect($this->sources->eventsFor($brandId))->firstWhere('id', $eventId);

        if ($known === null || $known['brandId'] !== $brandId) {
            throw ValidationException::withMessages([
                'eventId' => __('That event is not one of this brand\'s.'),
            ]);
        }
    }
}
