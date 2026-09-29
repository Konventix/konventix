<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Konventix\Competition\Database\Factories\StagePlanFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A stage's plan on the competition board (board design §4.1).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $stage_id
 * @property CarbonInterface|null $planned_starts_at
 * @property int $turnaround_minutes
 * @property int $reserve_minutes
 * @property int|null $entrant_count_override
 * @property int|null $leaderboard_minutes
 * @property bool $calibrate
 * @property array<string, array{turnaround?: int, reserve?: int}> $round_overrides
 * @property string|null $notes
 */
class StagePlan extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<StagePlanFactory> */
    use HasFactory, HasUlids;

    protected $table = 'competition_stage_plans';

    protected $fillable = [
        'stage_id', 'planned_starts_at', 'turnaround_minutes', 'reserve_minutes',
        'entrant_count_override', 'leaderboard_minutes', 'calibrate', 'round_overrides', 'notes',
    ];

    /**
     * @return BelongsTo<Stage, $this>
     */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'planned_starts_at' => 'datetime',
            'turnaround_minutes' => 'integer',
            'reserve_minutes' => 'integer',
            'entrant_count_override' => 'integer',
            'leaderboard_minutes' => 'integer',
            'calibrate' => 'boolean',
            'round_overrides' => 'array',
        ];
    }

    protected static function newFactory(): StagePlanFactory
    {
        return StagePlanFactory::new();
    }
}
