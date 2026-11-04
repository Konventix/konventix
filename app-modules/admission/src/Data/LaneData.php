<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Models\CheckpointLane;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One lane under a checkpoint on the Checkpoints tab (#655, D-BDG-13), with
 * how many scanners and label stations stand on it (they fall back to the
 * checkpoint if it is deleted).
 */
#[TypeScript]
final class LaneData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly int $deviceCount,
        public readonly int $stationCount,
    ) {}

    public static function ofLane(CheckpointLane $lane, int $deviceCount, int $stationCount): self
    {
        return new self($lane->id, $lane->name, $deviceCount, $stationCount);
    }
}
