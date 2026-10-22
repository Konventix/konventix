<?php

declare(strict_types=1);

namespace Konventix\Resources\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Who Resources may name on a public seat plan (ADR-0089): the account's
 * handle and its opt-in, and nothing else of the person.
 *
 * Maintained by `Listeners\ProjectSeatPerson` from `UserProfileUpdated`;
 * Resources may not import Identity's `User` (ADR-0004), and the real name,
 * the e-mail and the account's ULID never reach a public answer from here —
 * a plan names a place by `username`, which is what the person chose to be
 * known by (ADR-0051 §3, ADR-0065).
 *
 * Deliberately NOT `BelongsToBrand` — accounts are operator-global
 * (ADR-0016), so a handle would otherwise need a row per brand — and NOT
 * `HasUlids`: the key is the user's own ULID, assigned from the payload. No
 * factory; rows exist only through the projection, so a test emits the
 * Identity event instead.
 *
 * **A row is never deleted.** `anonymized_at` set makes it a tombstone
 * (`Support\PublicSeatNames::forget()` is the only writer): the person was
 * erased, and `isErased()` is the one question the projection asks before it
 * writes this id again, so an event already in flight when the erasure
 * landed, or a replay, cannot give the name back.
 *
 * @property string $user_id
 * @property string|null $username
 * @property bool $shows_seat_publicly
 * @property Carbon|null $anonymized_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SeatPerson extends Model
{
    protected $table = 'resource_seat_people';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['user_id', 'username', 'shows_seat_publicly', 'anonymized_at'];

    public static function isErased(string $userId): bool
    {
        return self::query()->whereKey($userId)->whereNotNull('anonymized_at')->exists();
    }

    /**
     * The handle of each given person who may be named: opted in, not erased,
     * and with a handle at all. Everybody else is absent — a person without a
     * handle gets no label, never a placeholder that could identify them.
     *
     * @param  list<string>  $userIds
     * @return array<string, string> handle by user id
     */
    public static function handlesOfThoseSharing(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /** @var array<string, string|null> $handles */
        $handles = self::query()
            ->whereIn('user_id', array_values(array_unique($userIds)))
            ->where('shows_seat_publicly', true)
            ->whereNull('anonymized_at')
            ->whereNotNull('username')
            ->pluck('username', 'user_id')
            ->all();

        return array_filter(
            $handles,
            static fn (?string $username): bool => is_string($username) && trim($username) !== '',
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shows_seat_publicly' => 'boolean',
            'anonymized_at' => 'datetime',
        ];
    }
}
