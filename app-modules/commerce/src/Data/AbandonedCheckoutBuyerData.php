<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;

/**
 * One buyer in the daily summary of abandoned checkouts who keeps failing to
 * finish one (D-NTF-08): the name the order console shows for them (null when
 * neither the account nor the billing party names one — the template says
 * "unknown buyer" in the reader's language), and how many checkouts and
 * payment attempts they abandoned since the last summary.
 */
final class AbandonedCheckoutBuyerData extends Data
{
    public function __construct(
        public readonly ?string $name,
        public readonly int $checkouts,
        public readonly int $attempts,
    ) {}
}
