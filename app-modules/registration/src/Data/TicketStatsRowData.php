<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Enums\TicketStatsState;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the `ticket-stats` block: the event sum (`name` null) or one
 * registration type. `sold`, `total` and `available` are null in a block
 * reduced to its status — the numbers are left out of the props, not hidden
 * by the component (D-REG-25) — and `total`/`available` are null for a group
 * with no ceiling (a type that draws on no quota).
 *
 * `salesStart` is an ISO-8601 instant, set only for `before-sale`: the
 * component prints it in the reader's own zone.
 */
#[TypeScript]
final class TicketStatsRowData extends Data
{
    public function __construct(
        public readonly ?string $name,
        public readonly TicketStatsState $state,
        public readonly ?string $salesStart = null,
        public readonly ?int $sold = null,
        public readonly ?int $total = null,
        public readonly ?int $available = null,
    ) {}
}
