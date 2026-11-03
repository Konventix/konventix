<?php

declare(strict_types=1);

namespace Konventix\Messaging\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The record that a notice reached a stage (#649 AP3; Support's
 * `support_request_escalations`, generalised). Unique per notice and
 * position: that constraint is the idempotency key of a stage being reached
 * once (D-ESC-10). Ids only, never names or addresses. `on_call_gap` marks a
 * stage that named the on-call roster and found nobody on call (D-NTF-11).
 *
 * @property string $id
 * @property string $notice_id
 * @property int $stage_position
 * @property list<string> $notified_user_ids
 * @property list<string> $skipped_user_ids
 * @property bool $on_call_gap
 * @property CarbonImmutable $reached_at
 */
class NoticeStageRun extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $table = 'messaging_notice_stage_runs';

    protected $fillable = [
        'notice_id',
        'stage_position',
        'notified_user_ids',
        'skipped_user_ids',
        'on_call_gap',
        'reached_at',
    ];

    /**
     * @return BelongsTo<Notice, $this>
     */
    public function notice(): BelongsTo
    {
        return $this->belongsTo(Notice::class, 'notice_id');
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'notified_user_ids' => 'array',
            'skipped_user_ids' => 'array',
            'on_call_gap' => 'boolean',
            'stage_position' => 'integer',
            'reached_at' => 'datetime',
        ];
    }
}
