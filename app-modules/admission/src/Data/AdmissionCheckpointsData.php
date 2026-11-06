<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An event's door checkpoints as the token API lists them: every door with
 * its lanes, in name order. An event has a handful, so the list is not paged.
 */
#[TypeScript]
final class AdmissionCheckpointsData extends Data
{
    /**
     * @param  list<CheckpointRowData>  $checkpoints
     */
    public function __construct(
        #[DataCollectionOf(CheckpointRowData::class)]
        public readonly array $checkpoints,
    ) {}
}
