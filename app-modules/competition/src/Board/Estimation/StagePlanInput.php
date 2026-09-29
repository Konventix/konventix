<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

use Carbon\CarbonImmutable;
use Konventix\Competition\Models\StagePlan;

/** A stage plan as the calculators read it (board design §4.1). */
final readonly class StagePlanInput
{
    /**
     * @param  array<string, array{turnaround?: int, reserve?: int}>  $roundOverrides
     */
    public function __construct(
        public int $turnaroundMinutes,
        public int $reserveMinutes,
        public ?CarbonImmutable $plannedStartsAt = null,
        public ?int $entrantCountOverride = null,
        public ?int $leaderboardMinutes = null,
        public bool $calibrate = true,
        public array $roundOverrides = [],
        public ?string $notes = null,
    ) {}

    public static function ofPlan(StagePlan $plan): self
    {
        return new self(
            turnaroundMinutes: $plan->turnaround_minutes,
            reserveMinutes: $plan->reserve_minutes,
            plannedStartsAt: $plan->planned_starts_at === null ? null : CarbonImmutable::instance($plan->planned_starts_at),
            entrantCountOverride: $plan->entrant_count_override,
            leaderboardMinutes: $plan->leaderboard_minutes,
            calibrate: $plan->calibrate,
            roundOverrides: $plan->round_overrides ?? [],
            notes: $plan->notes,
        );
    }
}
