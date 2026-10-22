<?php

declare(strict_types=1);

namespace Konventix\Platform\Seating;

/**
 * What `RowSeating::holdRow()` took (ADR-0090, design §6.1): the row claim,
 * the row with its label and its seat count — the quota units the
 * registration now holds on every quota of its type (D-REG-28) — and the
 * hold's deadline as an ISO 8601 instant, null for a hold without a clock.
 */
final readonly class RowHoldResult
{
    public function __construct(
        public string $claimId,
        public string $seatRowId,
        public string $label,
        public int $seatCount,
        public ?string $holdExpiresAt,
    ) {}
}
