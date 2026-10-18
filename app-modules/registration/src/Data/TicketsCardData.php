<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The dashboard's tickets card answer (#514): one entry per selected brand
 * that has a next event; none at all is the card's empty state.
 */
#[TypeScript]
final class TicketsCardData extends Data
{
    /**
     * @param  array<int, TicketsEventData>  $events
     */
    public function __construct(
        /** @var array<int, TicketsEventData> */
        #[DataCollectionOf(TicketsEventData::class)]
        public readonly array $events,
    ) {}
}
