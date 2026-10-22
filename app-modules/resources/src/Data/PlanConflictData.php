<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\ConflictReason;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A place the save would delete, recategorise or block while a booking in
 * state `held` or `confirmed` occupies it (design §6.3). Without a matching
 * `PlanConflictResolutionData` the save is refused with the list of these
 * (422 `{ conflicts }`) and nothing is written.
 *
 * A `row_booked` conflict (ADR-0090, design §4.3) is about a *row*: one entry
 * per booked row the save would change, `placeId` the first place it touches
 * (so the editor can reveal it), `rowId` and `rowLabel` the row, `bookings`
 * the bookings of the row claim. It takes no resolution — the save is refused
 * even when the editor sends `release` for the place.
 */
#[TypeScript]
final class PlanConflictData extends Data
{
    /**
     * @param  list<PlanConflictBookingData>  $bookings
     */
    public function __construct(
        public readonly string $placeId,
        public readonly ?string $ref,
        public readonly string $label,
        public readonly ConflictReason $reason,

        /** @var list<PlanConflictBookingData> */
        #[DataCollectionOf(PlanConflictBookingData::class)]
        public readonly array $bookings,

        public readonly ?string $rowId = null,
        public readonly ?string $rowLabel = null,
    ) {}
}
