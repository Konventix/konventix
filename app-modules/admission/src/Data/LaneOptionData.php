<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Models\CheckpointLane;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A lane as a select option on the Devices and Label stations tabs (#655,
 * D-BDG-13); `checkpointId` lets the page offer only the lanes of one
 * checkpoint.
 */
#[TypeScript]
final class LaneOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $checkpointId,
    ) {}

    public static function ofLane(CheckpointLane $lane): self
    {
        return new self($lane->id, $lane->name, $lane->checkpoint_id);
    }

    /**
     * @param  iterable<CheckpointLane>  $lanes
     * @return list<self>
     */
    public static function ofLanes(iterable $lanes): array
    {
        $rows = [];

        foreach ($lanes as $lane) {
            $rows[] = self::ofLane($lane);
        }

        return $rows;
    }
}
