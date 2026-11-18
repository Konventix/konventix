<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One person of an event's crew list, a row of the matrix (#661): the list row's
 * id, the person (a name and a handle, never an address) and the teams they are
 * in. `addedManually` is false for a person who is crew only through their
 * shifts, and `shiftCount` counts those. An empty `cells` is a person in no team.
 */
#[TypeScript]
final class CrewRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $userId,
        public readonly string $displayName,
        public readonly ?string $username,
        public readonly bool $addedManually,
        public readonly int $shiftCount,
        /** @var list<CrewCellData> */
        public readonly array $cells,
        public readonly ?string $seatResourceTypeId = null,
    ) {}
}
