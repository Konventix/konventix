<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The dashboard's event card answer (#525): one entry per selected brand
 * that has a next event; none at all is the card's empty state.
 */
#[TypeScript]
final class NextEventCardData extends Data
{
    /**
     * @param  array<int, NextEventData>  $events
     */
    public function __construct(
        /** @var array<int, NextEventData> */
        #[DataCollectionOf(NextEventData::class)]
        public readonly array $events,
    ) {}
}
