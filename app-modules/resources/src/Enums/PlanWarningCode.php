<?php

declare(strict_types=1);

namespace Konventix\Resources\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Non-blocking findings of a plan save (design §6.1 step 5): two places
 * overlap inside a zone, a place lies outside every zone, or — from ADR-0090
 * — a row mixes categories or is marked groups-only while singles already sit
 * in it (they stay). `PlanWarnings` (S2, Task 14) produces them,
 * `PlanWarningData::$code` carries them and the editor's validation panel
 * (S7, Task 56) groups by the string value.
 */
#[TypeScript]
enum PlanWarningCode: string
{
    case Overlap = 'overlap';
    case OutsideZone = 'outside_zone';
    case RowMixedCategories = 'row_mixed_categories';
    case RowGroupsOnlyOccupied = 'row_groups_only_occupied';
}
