<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Numeric;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * "Save this view" on the organiser's plan view (D-RES-03): the name the
 * organiser typed and the view as the scene holds it — clockwise quarter
 * turns, the plan point at the centre in whole millimetres, the zoom — and
 * the station it was taken from, if it was. The bounds only keep a hand-made
 * request sane (a plan is metres wide, the scene's zoom runs 0.05 to 8);
 * that the station belongs to the plan and that the name is free is
 * `CreatePlanViewPreset`'s to check.
 */
#[TypeScript]
final class PlanViewPresetSaveData extends Data
{
    public function __construct(
        #[Required, StringType, Min(1), Max(80)]
        public readonly string $name,

        #[Required, IntegerType, Min(0), Max(3)]
        public readonly int $quarterTurns,

        #[Required, IntegerType, Min(-1_000_000), Max(1_000_000)]
        public readonly int $panX,

        #[Required, IntegerType, Min(-1_000_000), Max(1_000_000)]
        public readonly int $panY,

        #[Required, Numeric, Min(0.01), Max(64)]
        public readonly float $zoom,

        #[Nullable, Ulid]
        public readonly ?string $stationId = null,
    ) {}
}
