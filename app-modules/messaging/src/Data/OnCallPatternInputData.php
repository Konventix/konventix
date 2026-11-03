<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The body of saving the weekly on-call pattern: every slot, as a whole list.
 */
#[TypeScript]
final class OnCallPatternInputData extends Data
{
    /**
     * @param  list<OnCallSlotInputData>  $slots
     */
    public function __construct(
        #[DataCollectionOf(OnCallSlotInputData::class), Max(500)]
        public readonly array $slots,
    ) {}
}
