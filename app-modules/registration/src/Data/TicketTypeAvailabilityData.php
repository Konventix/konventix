<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One ticket type of an event on the dashboard's tickets card (#514): units
 * sold (submitted, approved, confirmed — what holds a quota unit) against
 * the tightest linked quota; `capacity` null means no quota, no ceiling.
 * For a row ticket type the units are seats and `row` carries its rows,
 * people and seats (#611, D-REG-28); null for every other type.
 */
#[TypeScript]
final class TicketTypeAvailabilityData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly int $sold,
        public readonly ?int $capacity,
        public readonly ?RowTicketFiguresData $row = null,
    ) {}
}
