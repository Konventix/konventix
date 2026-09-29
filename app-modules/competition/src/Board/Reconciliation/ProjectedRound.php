<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Reconciliation;

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Estimation\RoundEstimate;

/** A round's projected window beside its planned one, and its actual span once known (§5.2). */
final readonly class ProjectedRound
{
    public function __construct(
        public RoundEstimate $estimate,
        public CarbonImmutable $projectedStartsAt,
        public CarbonImmutable $projectedEndsAt,
        public ?CarbonImmutable $actualStartsAt,
        public ?CarbonImmutable $actualEndsAt,
        public bool $finished,
        public bool $current,
    ) {}
}
