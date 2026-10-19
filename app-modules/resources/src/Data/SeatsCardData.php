<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The dashboard's seats card answer (#524): one entry per selected brand
 * whose next event has a published plan; none at all is the card's empty
 * state.
 */
#[TypeScript]
final class SeatsCardData extends Data
{
    /**
     * @param  array<int, SeatsEventData>  $events
     */
    public function __construct(
        /** @var array<int, SeatsEventData> */
        #[DataCollectionOf(SeatsEventData::class)]
        public readonly array $events,
    ) {}
}
