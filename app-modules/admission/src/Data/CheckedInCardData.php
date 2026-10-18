<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The "Heute eingecheckt" card's answer (#515): one entry per selected brand
 * whose next event is running; none is the card's empty state.
 */
#[TypeScript]
final class CheckedInCardData extends Data
{
    /**
     * @param  array<int, CheckedInEventData>  $events
     */
    public function __construct(
        /** @var array<int, CheckedInEventData> */
        #[DataCollectionOf(CheckedInEventData::class)]
        public readonly array $events,
    ) {}
}
