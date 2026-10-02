<?php

declare(strict_types=1);

namespace Konventix\Platform\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Database\Factories\InteractionReportFactory;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One report on a subject or comment (ADR-0076).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $reporter_user_id
 * @property string $module
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $event_id
 * @property ReportReason $reason
 * @property string|null $note
 * @property ReportState $state
 * @property ReportResolution|null $resolution
 * @property string|null $resolved_by_user_id
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class InteractionReport extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<InteractionReportFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['reporter_user_id', 'module', 'subject_type', 'subject_id', 'event_id', 'reason', 'note'];

    /**
     * @param  Builder<InteractionReport>  $query
     * @return Builder<InteractionReport>
     */
    public function scopeForTarget(Builder $query, string $module, string $type, string $id): Builder
    {
        return $query->where('module', $module)->where('subject_type', $type)->where('subject_id', $id);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => ReportReason::class,
            'state' => ReportState::class,
            'resolution' => ReportResolution::class,
            'resolved_at' => 'datetime',
        ];
    }

    protected static function newFactory(): InteractionReportFactory
    {
        return InteractionReportFactory::new();
    }
}
