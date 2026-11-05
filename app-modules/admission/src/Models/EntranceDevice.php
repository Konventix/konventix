<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Admission\Database\Factories\EntranceDeviceFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use SensitiveParameter;

/**
 * One enrolled scanner at a checkpoint (ADR-0033).
 *
 * Holds only a hash of its bearer token; the plaintext is shown once at
 * enrolment. Revocation is per device — losing a scanner locks out one row
 * instead of forcing every device at the venue to be re-tokened, which is
 * exactly what LanCore's single shared integration token could not do.
 *
 * The device holds no attendee data at all. Its credential grants the delta
 * feed and scan submission, both of which are PII-free by construction.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $checkpoint_id
 * @property string|null $lane_id
 * @property string $label
 * @property string $token_hash
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $expires_at
 * @property string|null $lock_pin_salt
 * @property string|null $lock_pin_hash
 * @property int|null $lock_pin_iterations
 * @property int $lock_idle_minutes
 * @property string|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EntranceDevice extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<EntranceDeviceFactory> */
    use HasFactory, HasUlids;

    protected $table = 'entrance_devices';

    /**
     * The PIN lock's salt and hash go to the device and nowhere else (#657):
     * not into a console page, a log line or a serialised model.
     *
     * @var list<string>
     */
    protected $hidden = ['lock_pin_salt', 'lock_pin_hash'];

    /**
     * The database default, so a model that was just created reads the same.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['lock_idle_minutes' => 5];

    protected $fillable = [
        'checkpoint_id',
        'lane_id',
        'label',
        'token_hash',
        'last_seen_at',
        'revoked_at',
        'expires_at',
        'created_by_user_id',
    ];

    /**
     * SHA-256 rather than a password hash: this is a high-entropy random
     * secret checked on every scan, not a human-chosen password, so the
     * stretching a slow hash buys is irrelevant while its cost is not.
     * Deterministic hashing is also what allows the single indexed lookup.
     */
    public static function hashToken(#[SensitiveParameter] string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    /**
     * Whether the door client of this device has a PIN lock (#657).
     */
    public function hasLockPin(): bool
    {
        return $this->lock_pin_hash !== null && $this->lock_pin_salt !== null && $this->lock_pin_iterations !== null;
    }

    /**
     * What the delta tells the door about its lock (#657, D-LCK-03): null for
     * a device without a PIN, which the door reads as "remove the lock and
     * unlock". `idle_seconds` 0 means it never locks by itself. Salt and hash
     * are no personal data (ADR-0033 stays PII-free) but are never logged.
     *
     * @return array{salt: string, iterations: int, hash: string, idle_seconds: int}|null
     */
    public function lockPayload(): ?array
    {
        if (! $this->hasLockPin()) {
            return null;
        }

        return [
            'salt' => (string) $this->lock_pin_salt,
            'iterations' => (int) $this->lock_pin_iterations,
            'hash' => (string) $this->lock_pin_hash,
            'idle_seconds' => $this->lock_idle_minutes * 60,
        ];
    }

    /**
     * @return BelongsTo<Checkpoint, $this>
     */
    public function checkpoint(): BelongsTo
    {
        return $this->belongsTo(Checkpoint::class);
    }

    /**
     * The lane of the checkpoint the scanner stands on (#655, D-BDG-13); null
     * is the checkpoint as a whole.
     *
     * @return BelongsTo<CheckpointLane, $this>
     */
    public function lane(): BelongsTo
    {
        return $this->belongsTo(CheckpointLane::class, 'lane_id');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Whether the token still opens the API at `$at`: not revoked, and either
     * no expiry (a legacy row) or an expiry strictly after `$at`. The expiry
     * instant itself is already past (entrance PWA design §5.1).
     */
    public function isUsableAt(CarbonInterface $at): bool
    {
        if ($this->isRevoked()) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->greaterThan($at);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    protected static function newFactory(): EntranceDeviceFactory
    {
        return EntranceDeviceFactory::new();
    }
}
