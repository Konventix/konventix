<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the add and rename lane dialogs post (#655, D-BDG-13). Uniqueness
 * within the checkpoint is `Actions\SaveCheckpointLane`'s to decide.
 */
#[TypeScript]
final class SaveLaneData extends Data
{
    public function __construct(
        public readonly string $name,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return ['name' => ['required', 'string', 'max:60']];
    }
}
