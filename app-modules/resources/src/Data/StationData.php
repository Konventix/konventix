<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Models\Station;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A station as the organiser's plan view needs it (ADR-0086, D-RES-03): the
 * viewpoint it offers — where it stands in plan millimetres and the *world*
 * heading it looks along, degrees clockwise from the plan's top edge
 * (`resource_stations`, written only by `StationProjector`). Not the plan
 * element: the document stays the plan viewer's own prop.
 */
#[TypeScript]
final class StationData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $planId,
        public readonly string $name,
        public readonly StationType $type,
        public readonly int $xMm,
        public readonly int $yMm,
        public readonly float $headingDegrees,
        public readonly bool $active,
    ) {}

    public static function ofStation(Station $station): self
    {
        return new self(
            id: $station->id,
            planId: $station->plan_id,
            name: $station->name,
            type: $station->type,
            xMm: $station->x_mm,
            yMm: $station->y_mm,
            headingDegrees: $station->heading_degrees,
            active: $station->active,
        );
    }
}
