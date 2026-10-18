<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One ticket type of an event on the dashboard's tickets card (#514): units
 * sold (submitted, approved, confirmed — what holds a quota unit) against
 * the tightest linked quota; `capacity` null means no quota, no ceiling.
 */
#[TypeScript]
final class TicketTypeAvailabilityData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly int $sold,
        public readonly ?int $capacity,
    ) {}
}
