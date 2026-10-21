<?php

declare(strict_types=1);

namespace Konventix\Resources\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Resources\Database\Factories\StationFactory;
use Konventix\Resources\Enums\StationType;

/**
 * A station of a plan: a check-in desk, an infopoint, a tournament desk, a
 * coffee bar or a pickup point (ADR-0086, D-RES-01). The projection of one
 * `station` element of the plan document — `id` is the element id, the other
 * columns are what `SavePlan` derived from it. Nothing else writes this
 * table.
 *
 * `x_mm`/`y_mm` are the station's *world* position in integer millimetres
 * (Y down) and `heading_degrees` its *world* heading, degrees clockwise from
 * the top edge of the plan, in `[0, 360)`: 0 looks up, 90 right, 180 down,
 * 270 left. `is_published` is the plan's state copied onto the row, as for
 * places; `active` is the operator's switch. A station is offered only when
 * it is published, active and not deleted (`scopeAvailable()`).
 *
 * Soft-deleted: a removed station keeps its id so a consumer that remembered
 * it can be told it is gone. Not personal data.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $plan_id
 * @property string $event_id
 * @property string $name
 * @property StationType $type
 * @property int $x_mm
 * @property int $y_mm
 * @property float $heading_degrees
 * @property bool $active
 * @property bool $is_published
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Station extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<StationFactory> */
    use HasFactory, HasUlids, SoftDeletes;

    protected $table = 'resource_stations';

    protected $fillable = [
        'plan_id',
        'event_id',
        'name',
        'type',
        'x_mm',
        'y_mm',
        'heading_degrees',
        'active',
        'is_published',
    ];

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    /**
     * What may be offered to a person: on a published plan and switched on.
     * Deleted rows are already gone from the default query.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query
            ->where($query->qualifyColumn('is_published'), true)
            ->where($query->qualifyColumn('active'), true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => StationType::class,
            'x_mm' => 'integer',
            'y_mm' => 'integer',
            'heading_degrees' => 'float',
            'active' => 'boolean',
            'is_published' => 'boolean',
        ];
    }

    protected static function newFactory(): StationFactory
    {
        return StationFactory::new();
    }
}
