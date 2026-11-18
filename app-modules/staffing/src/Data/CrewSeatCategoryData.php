<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A seating category of the event a crew member can sit in (#803): the id and
 * the name the crew list's "Seat" select shows. Read through Platform's
 * `SeatCategories`, so Staffing never touches Resources.
 */
#[TypeScript]
final class CrewSeatCategoryData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}
}
