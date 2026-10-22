<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Blocks\PublicSeatplanBlock;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the `public-seatplan` static-page block (D-RES-07): one
 * plan of one event, and what of it the page shows. The plan itself, its
 * occupancy and the viewer's own seat are looked up at view time by
 * {@see PublicSeatplanBlock} and the public endpoints — a page never stores
 * geometry or a count, and an event ULID plus a plan ULID are the only
 * foreign references a block may keep (ADR-0004).
 */
#[TypeScript]
final class PublicSeatplanBlockData extends Data
{
    public function __construct(
        #[Required, Ulid]
        public readonly string $eventId,

        #[Required, Ulid]
        public readonly string $planId,

        #[BooleanType]
        public readonly bool $showLegend = true,

        #[BooleanType]
        public readonly bool $showStations = true,

        #[BooleanType]
        public readonly bool $showAnnotations = true,
    ) {}
}
