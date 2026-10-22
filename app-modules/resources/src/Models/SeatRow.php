<?php

declare(strict_types=1);

namespace Konventix\Resources\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Resources\Database\Factories\SeatRowFactory;

/**
 * A row of a plan: places the organiser formed into one bookable unit
 * (ADR-0090, D-RES-09). The projection of one entry of the plan document's
 * `seatRows` — `id` is the entry's id, the other columns are what `SavePlan`
 * derived from it, through `Plans\SeatRowProjector`, which is the only writer
 * of the table. The members are the `resources` rows whose `seat_row_id`
 * names it; `seat_count` is how many there are.
 *
 * `groups_only` keeps singles out of the row (D-RES-11). Soft-deleted: a
 * dissolved row keeps its id, so the history of a row claim still finds its
 * row. A row is offered for a booking only while its plan is published, read
 * through the join, so there is no `is_published` here. Not personal data.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $plan_id
 * @property string $event_id
 * @property string $label
 * @property bool $groups_only
 * @property int $seat_count
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SeatRow extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<SeatRowFactory> */
    use HasFactory, HasUlids, SoftDeletes;

    protected $table = 'resource_seat_rows';

    protected $fillable = [
        'plan_id',
        'event_id',
        'label',
        'groups_only',
        'seat_count',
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
            'groups_only' => 'boolean',
            'seat_count' => 'integer',
        ];
    }

    protected static function newFactory(): SeatRowFactory
    {
        return SeatRowFactory::new();
    }
}
