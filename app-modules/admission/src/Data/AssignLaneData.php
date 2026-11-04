<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the Devices tab posts to put a scanner on a lane (#655, D-BDG-13);
 * null puts it back on the checkpoint as a whole.
 */
#[TypeScript]
final class AssignLaneData extends Data
{
    public function __construct(
        public readonly ?string $laneId = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return ['laneId' => ['nullable', 'string', 'max:26']];
    }
}
