<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The row of a row ticket a check-in desk points at (ADR-0090, #615): its
 * label, as the organiser named it ("Reihe 3"), and every place of it — the
 * desk rings the row, and the guest's own seat inside it once they picked
 * one. A ticket that belongs to a row ticket but has no seat of its own is
 * said to sit in this row with "place not chosen yet", never at one of the
 * row's other places.
 */
#[TypeScript]
final class LocatedRowData extends Data
{
    /**
     * @param  list<string>  $placeIds
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        /** @var list<string> */
        public readonly array $placeIds,
    ) {}
}
