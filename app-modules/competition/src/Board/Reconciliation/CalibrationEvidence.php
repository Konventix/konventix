<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Reconciliation;

/**
 * The map-weighted sums behind a calibration factor (board design §5.2): the
 * numerator is each finished wave's actual-to-planned ratio times its
 * weight, the denominator the weight alone. Kept apart from the clamped
 * factor itself so a competition's stages can add their sums together
 * before anyone clamps — a stage's factor alone would already have thrown
 * away how much evidence it was based on.
 *
 * Immutable and additive: `plus()` folds one stage's own finished waves into
 * the running total from the stages before it (spec §5.2, "per competition").
 */
final readonly class CalibrationEvidence
{
    public static function none(): self
    {
        return new self(0.0, 0.0);
    }

    public function __construct(
        public float $weighted,
        public float $weights,
    ) {}

    public function plus(self $other): self
    {
        return new self($this->weighted + $other->weighted, $this->weights + $other->weights);
    }

    public function factor(float $min, float $max): float
    {
        if ($this->weights <= 0.0) {
            return 1.0;
        }

        return max($min, min($max, $this->weighted / $this->weights));
    }
}
