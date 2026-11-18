<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the label batch dialog on the attendee list names before it queues
 * anything (#801): how many labels each button would print for the list as it
 * is filtered now, and whether the list is longer than one batch takes.
 */
#[TypeScript]
final class LabelBatchPlanData extends Data
{
    public function __construct(
        public readonly int $listed,
        public readonly bool $listedLimited,
        public readonly int $missing,
        public readonly bool $missingLimited,
        public readonly int $limit,
    ) {}
}
