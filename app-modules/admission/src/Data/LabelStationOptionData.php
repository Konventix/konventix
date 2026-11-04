<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A usable label station as a select option on the ticket's reprint button (#655).
 */
#[TypeScript]
final class LabelStationOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
    ) {}
}
