<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Models\LabelStation;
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
        /** Seen by the server within the last minute or so; the label batch dialog says so (#801). */
        public readonly bool $online = false,
        /** False for a station that says it prints A6 only: it never fetches a label job. */
        public readonly bool $printsLabels = true,
    ) {}

    /**
     * @param  iterable<LabelStation>  $models
     * @return list<self>
     */
    public static function ofModels(iterable $models): array
    {
        $rows = [];

        foreach ($models as $model) {
            $rows[] = new self(
                $model->id,
                $model->label,
                $model->isOnlineAt(now()),
                $model->prints === null || in_array('label', $model->prints, true),
            );
        }

        return $rows;
    }
}
