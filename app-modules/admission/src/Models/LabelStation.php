<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Admission\Database\Factories\LabelStationFactory;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\PrinterState;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use SensitiveParameter;

/**
 * One enrolled label printer station (#655, D-BDG-02): a Raspberry Pi that
 * pulls print jobs. Hashed bearer token, shown once, like `EntranceDevice`
 * (ADR-0033) but a class of its own: a station receives personal data, an
 * entrance device never does.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $checkpoint_id
 * @property string|null $lane_id
 * @property string $label
 * @property string $token_hash
 * @property int $rotate
 * @property bool $print_on_check_in
 * @property Carbon|null $last_seen_at
 * @property string|null $client_version
 * @property PrinterState|null $printer_state
 * @property int|null $labels_remaining
 * @property list<string>|null $prints
 * @property string|null $status_detail
 * @property Carbon|null $status_reported_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $expires_at
 * @property string|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class LabelStation extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<LabelStationFactory> */
    use HasFactory, HasUlids;

    /** Recognisable in a config file or a leaked log. */
    public const string TOKEN_PREFIX = 'kls_';

    /**
     * "Online" for routing (#655, D-BDG-13): the station asked for work within
     * this many seconds. The Pi polls far more often than that.
     */
    public const int ONLINE_WITHIN_SECONDS = 60;

    protected $table = 'admission_label_stations';

    protected $fillable = [
        'event_id',
        'checkpoint_id',
        'lane_id',
        'label',
        'token_hash',
        'rotate',
        'print_on_check_in',
        'last_seen_at',
        'client_version',
        'printer_state',
        'labels_remaining',
        'status_detail',
        'status_reported_at',
        'revoked_at',
        'expires_at',
        'created_by_user_id',
    ];

    public static function hashToken(#[SensitiveParameter] string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    /**
     * @return BelongsTo<Checkpoint, $this>
     */
    public function checkpoint(): BelongsTo
    {
        return $this->belongsTo(Checkpoint::class);
    }

    /**
     * The lane this printer is paired with; it implies the lane's checkpoint.
     * Null is every lane of `checkpoint_id` (or the whole event without one).
     *
     * @return BelongsTo<CheckpointLane, $this>
     */
    public function lane(): BelongsTo
    {
        return $this->belongsTo(CheckpointLane::class, 'lane_id');
    }

    public function isOnlineAt(CarbonInterface $at): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->greaterThanOrEqualTo($at->copy()->subSeconds(self::ONLINE_WITHIN_SECONDS));
    }

    /**
     * Seen "recently" for the console's warning: a poll takes seconds, so a
     * station silent for this long has a problem the operator should look at.
     */
    public const int STALE_AFTER_SECONDS = 180;

    public function isStaleAt(CarbonInterface $at): bool
    {
        return $this->last_seen_at === null
            || $this->last_seen_at->lessThan($at->copy()->subSeconds(self::STALE_AFTER_SECONDS));
    }

    /**
     * Why a station with open jobs is not getting them printed, or null when
     * all is well (label-station#3): its printer reports `stopped`, or it has
     * not asked for work lately. Without open jobs nothing is waiting, so
     * there is nothing to warn about; a revoked or expired station is not
     * expected to print. The console's warning and the stalled-stations gauge
     * share this.
     *
     * @return 'printer_stopped'|'not_seen'|null
     */
    public function stallReasonAt(CarbonInterface $at, int $openJobs): ?string
    {
        if ($openJobs <= 0 || ! $this->isUsableAt($at)) {
            return null;
        }

        return match (true) {
            $this->printer_state === PrinterState::Stopped => 'printer_stopped',
            $this->isStaleAt($at) => 'not_seen',
            default => null,
        };
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isUsableAt(CarbonInterface $at): bool
    {
        if ($this->isRevoked()) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->greaterThan($at);
    }

    /**
     * Whether the station's client said it prints this medium (#759, D-BDG-28).
     * A station that never said (every client up to 1.2.0) prints labels only.
     */
    public function printsMedium(BadgeMedium $medium): bool
    {
        return in_array($medium->value, $this->prints ?? [BadgeMedium::Label->value], true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rotate' => 'integer',
            'print_on_check_in' => 'boolean',
            'last_seen_at' => 'datetime',
            'printer_state' => PrinterState::class,
            'labels_remaining' => 'integer',
            'prints' => 'array',
            'status_reported_at' => 'datetime',
            'revoked_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    protected static function newFactory(): LabelStationFactory
    {
        return LabelStationFactory::new();
    }
}
