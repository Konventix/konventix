<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A row a row ticket could move to right now (ADR-0090 point 6, design
 * §7.3/§7.4): completely empty, every place open to the ticket's categories,
 * on a published plan of the event — and, for the buyer, within the type's
 * size range. `fitsRange` says whether the organiser's choice stays inside
 * that range; `placeIds` lets the plan highlight the row. A snapshot: the
 * move re-checks everything under the row's lock.
 */
#[TypeScript]
final class RowTargetData extends Data
{
    /**
     * @param  list<string>  $placeIds
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $planId,
        public readonly string $planName,
        public readonly ?string $zone,
        public readonly int $seatCount,
        public readonly bool $groupsOnly,
        public readonly bool $fitsRange,
        /** @var list<string> */
        public readonly array $placeIds,
    ) {}
}
