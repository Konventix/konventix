<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Admission\Database\Factories\LabelJobFactory;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One label to print at one station (#655). Holds the job's facts only: the
 * rendered label is never stored, it is drawn from the admission's current
 * badge settings when the station asks for it.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $label_station_id
 * @property string $event_id
 * @property string|null $admission_id
 * @property LabelJobKind $kind
 * @property BadgeMedium $medium
 * @property LabelJobStatus $status
 * @property array<string, mixed>|null $test_fields
 * @property string|null $failure_reason
 * @property string|null $requested_by_user_id
 * @property Carbon|null $fetched_at
 * @property Carbon|null $printed_at
 * @property Carbon|null $failed_at
 * @property Carbon|null $expired_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class LabelJob extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<LabelJobFactory> */
    use HasFactory, HasUlids;

    /** Minutes after which an unfinished job is no longer worth printing. */
    public const int EXPIRES_AFTER_MINUTES = 30;

    /** Seconds before a fetched, unacknowledged job is handed out again. */
    public const int REDELIVER_AFTER_SECONDS = 60;

    public const int PRUNE_AFTER_DAYS = 30;

    protected $table = 'admission_label_jobs';

    /** @var array<string, mixed> */
    protected $attributes = ['medium' => 'label'];

    protected $fillable = [
        'label_station_id',
        'event_id',
        'admission_id',
        'kind',
        'medium',
        'status',
        'test_fields',
        'failure_reason',
        'requested_by_user_id',
        'fetched_at',
        'printed_at',
        'failed_at',
        'expired_at',
    ];

    public function isExpiredAt(CarbonInterface $now): bool
    {
        return $this->status === LabelJobStatus::Expired
            || ($this->status->isOpen() && $this->created_at !== null && $this->created_at->lessThanOrEqualTo($now->toImmutable()->subMinutes(self::EXPIRES_AFTER_MINUTES)));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => LabelJobKind::class,
            'medium' => BadgeMedium::class,
            'status' => LabelJobStatus::class,
            'test_fields' => 'array',
            'fetched_at' => 'datetime',
            'printed_at' => 'datetime',
            'failed_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    protected static function newFactory(): LabelJobFactory
    {
        return LabelJobFactory::new();
    }
}
