<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A row the organiser formed by hand in the plan editor (ADR-0090,
 * D-RES-09): any places, independent of the layout `group`, that a row
 * ticket books as one. An entry of the document's `seatRows`; the members
 * are the `place` elements whose `seatRowId` names it — one field on the
 * place, so a place is in at most one row by construction.
 *
 * `label` is what the buyer sees ("Reihe 3"), 1 to 40 characters, unique per
 * plan ignoring case (`Plans\PlanInvariants`). `groupsOnly` keeps singles
 * out of the row (D-RES-11); it is a switch on the row, never a conflict.
 * `id` is a client-minted ULID and the `resource_seat_rows.id` of the
 * projection.
 */
#[TypeScript]
final class SeatRowData extends Data
{
    public const int LABEL_MAX = 40;

    public function __construct(
        #[Required, Ulid]
        public readonly string $id,

        #[Required, StringType, Min(1), Max(self::LABEL_MAX)]
        public readonly string $label,

        #[Required, BooleanType]
        public readonly bool $groupsOnly = false,
    ) {}
}
