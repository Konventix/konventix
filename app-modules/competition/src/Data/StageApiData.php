<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;
use Spatie\LaravelData\Data;

/**
 * A stage as the token API answers it (#666): its id and place in the
 * competition, whether its bracket is drawn (a drawn stage cannot be removed),
 * and its plan in the shape `StagePlanData` takes back, so a client can find
 * the ids the stage endpoints address and read before it writes.
 */
final class StageApiData extends Data
{
    /**
     * @param  array<string, mixed>|null  $settings
     */
    public function __construct(
        public readonly string $id,
        public readonly int $sequence,
        public readonly string $name,
        public readonly string $format,
        public readonly StageEntrySource $entrySource,
        public readonly ?int $advanceCount,
        public readonly ?array $settings,
        public readonly bool $generated,
        public readonly StagePlanData $plan,
    ) {}

    /**
     * A competition's stages with their plans, in the order given.
     *
     * @param  iterable<Stage>  $stages
     * @param  Collection<array-key, StagePlan>  $plans  keyed by stage id
     * @return list<self>
     */
    public static function ofStages(iterable $stages, Collection $plans): array
    {
        $rows = [];

        foreach ($stages as $stage) {
            $rows[] = self::ofStage($stage, $plans->get($stage->getKey()));
        }

        return $rows;
    }

    public static function ofStage(Stage $stage, ?StagePlan $plan): self
    {
        // A stage older than its plan row reads as the defaults the board uses (`EnsureStagePlan::defaultsFor`): a read never writes.
        $attributes = $plan === null ? EnsureStagePlan::defaultsFor($stage) : $plan->attributesToArray();

        return new self(
            id: (string) $stage->getKey(),
            sequence: $stage->sequence,
            name: $stage->name,
            format: $stage->format,
            entrySource: $stage->entry_source,
            advanceCount: $stage->advance_count,
            settings: $stage->settings,
            generated: $stage->isGenerated(),
            plan: new StagePlanData(
                turnaroundMinutes: (int) $attributes['turnaround_minutes'],
                reserveMinutes: (int) $attributes['reserve_minutes'],
                calibrate: (bool) $attributes['calibrate'],
                plannedStartsAt: ($attributes['planned_starts_at'] ?? null) === null ? null : CarbonImmutable::parse($attributes['planned_starts_at'])->toIso8601String(),
                entrantCountOverride: $attributes['entrant_count_override'] === null ? null : (int) $attributes['entrant_count_override'],
                leaderboardMinutes: $attributes['leaderboard_minutes'] === null ? null : (int) $attributes['leaderboard_minutes'],
                notes: $attributes['notes'],
                roundOverrides: (array) ($attributes['round_overrides'] ?? []),
            ),
        );
    }
}
