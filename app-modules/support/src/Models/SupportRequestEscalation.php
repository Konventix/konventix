<?php

declare(strict_types=1);

namespace Konventix\Support\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Konventix\Support\Database\Factories\SupportRequestEscalationFactory;

/**
 * The record that a request reached a stage (#464). Unique per request and
 * position: that constraint is the idempotency key of a stage being reached
 * once. Ids only, never names or addresses.
 *
 * @property string $id
 * @property string $support_request_id
 * @property int $stage_position
 * @property list<string> $notified_user_ids
 * @property list<string> $skipped_user_ids
 * @property CarbonImmutable $escalated_at
 */
class SupportRequestEscalation extends Model
{
    /** @use HasFactory<SupportRequestEscalationFactory> */
    use HasFactory, HasUlids;

    public $timestamps = false;

    protected $table = 'support_request_escalations';

    protected $fillable = [
        'support_request_id',
        'stage_position',
        'notified_user_ids',
        'skipped_user_ids',
        'escalated_at',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'notified_user_ids' => 'array',
            'skipped_user_ids' => 'array',
            'stage_position' => 'integer',
            'escalated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SupportRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(SupportRequest::class, 'support_request_id');
    }

    protected static function newFactory(): SupportRequestEscalationFactory
    {
        return SupportRequestEscalationFactory::new();
    }
}
