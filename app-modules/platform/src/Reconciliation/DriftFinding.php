<?php

declare(strict_types=1);

namespace Konventix\Platform\Reconciliation;

/**
 * One disagreement between two modules' read models: which check saw it, in
 * which brand, about which subject (an order, a registration, an admission),
 * and in words what disagrees.
 */
final readonly class DriftFinding
{
    public function __construct(
        public string $check,
        public ?string $brandId,
        public string $subjectId,
        public string $detail,
    ) {}
}
