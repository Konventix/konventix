<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

use Carbon\CarbonImmutable;
use Konventix\Competition\Enums\PauseKind;

/**
 * One pause as the calculators see it (board design §4.2): a half-open
 * window `[startsAt, endsAt)` and the rate progress runs at inside it — 0
 * for a stop, the factor (clamped to 0.05..0.95, default 0.30) for a slow.
 */
final readonly class PauseWindow
{
    public function __construct(
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public PauseKind $kind,
        public ?float $slowFactor = null,
        public ?string $label = null,
    ) {}

    public function rate(): float
    {
        if ($this->kind === PauseKind::Stop) {
            return 0.0;
        }

        return max(0.05, min(0.95, $this->slowFactor ?? 0.3));
    }

    public function covers(CarbonImmutable $at): bool
    {
        return $at >= $this->startsAt && $at < $this->endsAt;
    }
}
