<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One place a check-in desk points at (D-RES-04, F3c): the element id the
 * plan scene highlights (element id equals resource id, ADR-0060), the plan it
 * is drawn on, and how a person says it — the place's ref, its zone and its
 * category. No holder name: the desk already knows whom it asked about.
 */
#[TypeScript]
final class LocatedPlaceData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $planId,
        public readonly string $ref,
        public readonly ?string $zone,
        public readonly string $category,
    ) {}
}
