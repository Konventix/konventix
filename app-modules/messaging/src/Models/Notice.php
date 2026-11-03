<?php

declare(strict_types=1);

namespace Konventix\Messaging\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Konventix\Messaging\Notices\NoticeDelivery;

/**
 * One raised notice (#649 AP3): the instance a chain runs for, the entry a
 * daily summary reports, or the single in-app notice (D-NTF-05).
 *
 * Operator-level and deliberately not brand-scoped: `brand_id` is null for a
 * subject without a brand (a console filing), and the tick, the summary and
 * the console read it without a resolved brand. `subject_type`/`subject_id`
 * name the module's own row (ADR-0004: Messaging never reads it), and
 * `payload` is what the module handed over, as an array (ADR-0048 point 3:
 * the payload and the wording stay the module's).
 *
 * `stage_reached` is the highest configured position reached so far and
 * `next_stage_at` when the next applicable stage is due; null means nothing
 * is pending. The first acknowledgement (D-NTF-04) is kept on the row.
 *
 * @property string $id
 * @property string $notice_type
 * @property string $operator_id
 * @property string|null $brand_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $dedupe_key
 * @property NoticeDelivery $delivery_mode
 * @property int $stage_reached
 * @property CarbonImmutable|null $next_stage_at
 * @property CarbonImmutable|null $acknowledged_at
 * @property string|null $acknowledged_by_user_id
 * @property array<string, mixed> $payload
 * @property CarbonImmutable|null $summarised_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Notice extends Model
{
    use HasUlids;

    protected $table = 'messaging_notices';

    protected $fillable = [
        'notice_type',
        'operator_id',
        'brand_id',
        'subject_type',
        'subject_id',
        'dedupe_key',
        'delivery_mode',
        'stage_reached',
        'next_stage_at',
        'acknowledged_at',
        'acknowledged_by_user_id',
        'payload',
        'summarised_at',
    ];

    /**
     * @return HasMany<NoticeStageRun, $this>
     */
    public function stageRuns(): HasMany
    {
        return $this->hasMany(NoticeStageRun::class, 'notice_id')->orderBy('stage_position');
    }

    public function isAcknowledged(): bool
    {
        return $this->acknowledged_at !== null;
    }

    /**
     * Notices whose next stage is due: a clock at or before the instant and
     * no acknowledgement. The tick re-reads each under its row lock.
     *
     * @param  Builder<Notice>  $query
     * @return Builder<Notice>
     */
    public function scopeDue(Builder $query, CarbonImmutable $at): Builder
    {
        return $query->whereNotNull('next_stage_at')
            ->where('next_stage_at', '<=', $at)
            ->whereNull('acknowledged_at');
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'delivery_mode' => NoticeDelivery::class,
            'stage_reached' => 'integer',
            'next_stage_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'payload' => 'array',
            'summarised_at' => 'datetime',
        ];
    }
}
