<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

/** The processor's answer for one mail: the outcome and, for a bounce, its kind (run log counts). */
final readonly class ProcessedBounce
{
    public function __construct(
        public BounceOutcome $outcome,
        public ?BounceKind $kind = null,
    ) {}
}
