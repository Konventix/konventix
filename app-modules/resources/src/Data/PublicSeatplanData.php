<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The public seat plan (D-RES-07): the plan as the read-only scene renders it
 * and the categories its places belong to. `plan` is a {@see PlanViewData}
 * so the very same scene serves the picker, the editor and this block, but
 * its document is the public subset (`Support\PublicSeatplanDocument`:
 * zones, groups, places, fixtures, annotations and active stations, with
 * the editor's own bookkeeping removed) and it carries no background — a
 * raster behind the plan is a media id of the library, not of this page.
 * Categories are those the plan's places use, without their description.
 *
 * Where a place is free or taken is not here: that is
 * {@see PublicSeatplanOccupancyData}, which changes every few seconds while
 * this changes only when the plan is saved.
 *
 * `ended` travels here rather than in the block's props because it flips on
 * the clock: this answer lives for minutes, a page composition much longer.
 */
#[TypeScript]
final class PublicSeatplanData extends Data
{
    /**
     * @param  list<CategoryData>  $categories
     */
    public function __construct(
        public readonly string $eventId,
        public readonly PlanViewData $plan,

        /** @var list<CategoryData> */
        #[DataCollectionOf(CategoryData::class)]
        public readonly array $categories,

        public readonly bool $ended,
    ) {}
}
