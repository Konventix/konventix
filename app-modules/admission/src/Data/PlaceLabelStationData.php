<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the Label stations tab posts to move a station (#655, D-BDG-13): both
 * null is the whole event, a checkpoint alone is all its lanes, a lane implies
 * its checkpoint.
 */
#[TypeScript]
final class PlaceLabelStationData extends Data
{
    public function __construct(
        public readonly ?string $checkpointId = null,
        public readonly ?string $laneId = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'checkpointId' => ['nullable', 'string', 'max:26'],
            'laneId' => ['nullable', 'string', 'max:26'],
        ];
    }
}
