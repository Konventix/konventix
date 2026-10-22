<?php

declare(strict_types=1);

namespace Konventix\Resources\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Resources\Database\Factories\PlanViewPresetFactory;

/**
 * A named view of a plan the organiser saved from the plan view (D-RES-03):
 * the quarter turn, the plan point at the centre and the zoom. Per plan,
 * shared by everyone who may view it, and deliberately not part of the plan
 * document, so the document, the projection and the export format never see
 * it. Written by `CreatePlanViewPreset`, `RenamePlanViewPreset` and
 * `DeletePlanViewPreset` only.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $plan_id
 * @property string $name
 * @property int $quarter_turns
 * @property int $pan_x
 * @property int $pan_y
 * @property float $zoom
 * @property string|null $station_id
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PlanViewPreset extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<PlanViewPresetFactory> */
    use HasFactory, HasUlids;

    protected $table = 'resource_plan_views';

    protected $fillable = [
        'plan_id',
        'name',
        'quarter_turns',
        'pan_x',
        'pan_y',
        'zoom',
        'station_id',
        'created_by',
    ];

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quarter_turns' => 'integer',
            'pan_x' => 'integer',
            'pan_y' => 'integer',
            'zoom' => 'float',
        ];
    }

    protected static function newFactory(): PlanViewPresetFactory
    {
        return PlanViewPresetFactory::new();
    }
}
