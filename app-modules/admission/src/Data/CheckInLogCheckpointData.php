<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A checkpoint of the event, for the check-in log's checkpoint filter. */
#[TypeScript]
final class CheckInLogCheckpointData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}
}
