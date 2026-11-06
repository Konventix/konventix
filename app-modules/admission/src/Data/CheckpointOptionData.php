<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Models\Checkpoint;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A door checkpoint as a select option on the Devices tab.
 */
#[TypeScript]
final class CheckpointOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}

    /**
     * @param  iterable<Checkpoint>  $models
     * @return list<self>
     */
    public static function ofModels(iterable $models): array
    {
        $rows = [];

        foreach ($models as $model) {
            $rows[] = new self($model->id, $model->name);
        }

        return $rows;
    }
}
