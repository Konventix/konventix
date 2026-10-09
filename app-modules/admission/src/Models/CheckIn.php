<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Admission\Database\Factories\CheckInFactory;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One scan at a door — accepted or rejected, both recorded.
 *
 * `registration_id` is denormalized from the admission deliberately: ADR-0037
 * blocks a refund on a checked-in admission, and Commerce answers that from
 * its own read model fed by Admission's events — never by reading these
 * tables. Carrying the id here is what lets the emitted events carry it.
 *
 * `holder_user_id` is who held the ticket at the scan (#443): attendance
 * belongs to that person and does not move when the ticket is transferred
 * later. Null on a rejection and on a scan of a ticket nobody held.
 *
 * `scanned_at` and `synced_at` are separate because the offline client
 * (ADR-0033) buffers: a scan can reach the server minutes or hours after it
 * happened, and the audit trail has to say when the person actually walked in.
 *
 * `actor_user_id` is the admin who checked the holder in from the console, null
 * for a door scan; `conditions_checked` is the `[{key, outcome}]` list answered
 * on an accepted check-in (attendee-list design §3.1, ADR-0066 §6.4).
 * `operator_user_id` / `operator_label` are the name tag of the device operator
 * (entrance PWA D-ENT-02): a crew user id, or typed text. `actor_user_id` stays
 * the console admin.
 *
 * @property string $id
 * @property string $brand_id
 * @property string|null $admission_id
 * @property string|null $registration_id
 * @property string|null $holder_user_id
 * @property string|null $checkpoint_id
 * @property string|null $device_id
 * @property string|null $actor_user_id
 * @property string|null $operator_user_id
 * @property string|null $operator_label
 * @property string|null $event_day_id
 * @property string $direction
 * @property CheckInResult $result
 * @property string|null $reason_code
 * @property list<array{key: string, outcome: string, source?: 'type'|'event'}>|null $conditions_checked
 * @property Carbon $scanned_at
 * @property Carbon|null $synced_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancelled_by_device_id
 * @property string|null $cancelled_by_operator_user_id
 * @property string|null $cancelled_by_operator_label
 * @property string|null $client_cancel_id
 * @property string $client_scan_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CheckIn extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CheckInFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'admission_id',
        'registration_id',
        'holder_user_id',
        'checkpoint_id',
        'device_id',
        'event_day_id',
        'direction',
        'result',
        'reason_code',
        'scanned_at',
        'synced_at',
        'client_scan_id',
        'actor_user_id',
        'operator_user_id',
        'operator_label',
        'conditions_checked',
    ];

    /**
     * @return BelongsTo<Admission, $this>
     */
    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class);
    }

    /**
     * Accepted rows that still count. Everything that asks "is this ticket
     * in", "was this ticket ever used" or "which answers did the door record"
     * goes through here: a cancelled check-in (D-ENT-06) is kept for the audit
     * trail and is otherwise as if it never happened.
     *
     * @param  Builder<CheckIn>  $query
     * @return Builder<CheckIn>
     */
    public function scopeStanding(Builder $query): Builder
    {
        return $query
            ->where($query->getModel()->qualifyColumn('result'), CheckInResult::Accepted)
            ->whereNull($query->getModel()->qualifyColumn('cancelled_at'));
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'result' => CheckInResult::class,
            'conditions_checked' => 'array',
            'scanned_at' => 'datetime',
            'synced_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function newFactory(): CheckInFactory
    {
        return CheckInFactory::new();
    }
}
