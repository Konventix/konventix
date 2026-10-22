<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The row a console place belongs to when a row ticket holds it (ADR-0090,
 * D-RES-14): the row and its label, the group name the buyer gave it, the
 * claim, and whether somebody has **picked** this seat — a booking bound to a
 * ticket. An unpicked seat belongs to the row, not to the buyer, so the plan
 * names nobody on it ("Platz offen").
 *
 * The console always shows the group name, whatever the public switch says;
 * no public answer carries this class. `canEditGroupName` is the viewer's
 * `resources.book-on-behalf`: the details panel offers the organiser's edit
 * (`SetRowGroupName` in operator mode, which checks it again).
 */
#[TypeScript]
final class PlanOccupancySeatRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly ?string $groupName,
        public readonly string $claimId,
        public readonly bool $picked,
        public readonly bool $canEditGroupName = false,
    ) {}
}
