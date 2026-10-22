<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Models\PlanViewPreset;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A saved view as the organiser's plan view lists it (D-RES-03). `mine` says
 * the viewer saved it: the page lets the author rename and delete it, and a
 * holder of `manage-plans` anybody's — the Action decides, this only tells
 * the page whether to offer the buttons. The author is never named.
 */
#[TypeScript]
final class PlanViewPresetData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $planId,
        public readonly string $name,
        public readonly int $quarterTurns,
        public readonly int $panX,
        public readonly int $panY,
        public readonly float $zoom,
        public readonly ?string $stationId,
        public readonly bool $mine,
    ) {}

    public static function ofPreset(PlanViewPreset $preset, ?string $viewerId): self
    {
        return new self(
            id: $preset->id,
            planId: $preset->plan_id,
            name: $preset->name,
            quarterTurns: $preset->quarter_turns,
            panX: $preset->pan_x,
            panY: $preset->pan_y,
            zoom: $preset->zoom,
            stationId: $preset->station_id,
            mine: $viewerId !== null && $preset->created_by === $viewerId,
        );
    }
}
