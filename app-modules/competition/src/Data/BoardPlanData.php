<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Board\Estimation\StagePlanInput;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The plan behind a block, as the Plan tab edits it (board design §4.1, §7.4). */
#[TypeScript]
final class BoardPlanData extends Data
{
    /**
     * @param  array<string, array{turnaround?: int, reserve?: int}>  $roundOverrides
     */
    public function __construct(
        public readonly ?string $plannedStartsAt,
        public readonly int $turnaroundMinutes,
        public readonly int $reserveMinutes,
        public readonly ?int $entrantCountOverride,
        public readonly ?int $leaderboardMinutes,
        public readonly bool $calibrate,
        public readonly ?string $notes,
        public readonly array $roundOverrides,
    ) {}

    public static function ofInput(StagePlanInput $plan): self
    {
        return new self(
            plannedStartsAt: $plan->plannedStartsAt?->toIso8601String(),
            turnaroundMinutes: $plan->turnaroundMinutes,
            reserveMinutes: $plan->reserveMinutes,
            entrantCountOverride: $plan->entrantCountOverride,
            leaderboardMinutes: $plan->leaderboardMinutes,
            calibrate: $plan->calibrate,
            notes: $plan->notes,
            roundOverrides: $plan->roundOverrides,
        );
    }
}
