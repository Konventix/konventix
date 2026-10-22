<?php

declare(strict_types=1);

namespace Konventix\Community\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Community's operator-wide profile read model (ADR-0004): one row per
 * account Community has ever heard of, keyed by the user's own ULID and
 * projected from Identity's events by `Listeners\ProjectCommunityProfile` —
 * idempotent, replayable, and rebuildable from a replay of those events.
 *
 * Deliberately NOT `BelongsToBrand` (accounts are operator-global, ADR-0016)
 * and NOT `HasUlids` (the key comes from the event payload, never generated).
 * No factory: rows exist only through the projection, so tests emit the
 * Identity event instead of inventing a profile (Author-model precedent,
 * `app-modules/content`).
 *
 * @property string $id
 * @property string $username
 * @property string $display_name
 * @property string|null $tagline
 * @property string|null $status_emoji
 * @property array<string, string>|null $social_links
 * @property string $visibility
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read CommunityMember|null $member
 */
class CommunityProfile extends Model
{
    protected $table = 'community_profiles';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * Mirrors Identity's `ProfileVisibility` enum values (ADR-0052) as
     * plain strings — a module may not import another module's enum
     * (ADR-0004, `tests/Unit/ArchitectureTest.php`), so `visibility` is
     * stored and matched on as the string the projected event carried.
     */
    public const string VISIBILITY_PUBLIC = 'public';

    public const string VISIBILITY_INTERNAL = 'internal';

    public const string VISIBILITY_EVENT = 'event';

    protected $fillable = ['id', 'username', 'display_name', 'tagline', 'status_emoji', 'social_links', 'visibility'];

    /**
     * Handles (`username`) for a set of user ids, keyed by id — the only
     * name a participant surface may print (ADR-0065). An account Community
     * has not heard of yet is absent from the answer and the surface prints
     * a neutral placeholder, never `display_name`, the e-mail or the ULID.
     *
     * Operator-global like the model itself (ADR-0016), so there is no brand
     * scope to escape.
     *
     * @param  array<int, mixed>  $userIds  as `pluck()` hands them over
     * @return array<string, string>
     */
    public static function usernamesFor(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, is_string(...))));

        if ($userIds === []) {
            return [];
        }

        /** @var array<string, mixed> $usernames */
        $usernames = self::query()->whereIn('id', $userIds)->pluck('username', 'id')->all();

        return array_map(strval(...), array_filter($usernames, static fn (mixed $username): bool => is_string($username) && $username !== ''));
    }

    /**
     * This account's membership row on the **resolved** brand:
     * `CommunityMember` is brand-owned, so `BrandScope` picks the brand —
     * the same row `ProfileAccess` asks about. Null where the account is no
     * member of this brand (and always on the admin host, ADR-0029).
     *
     * @return HasOne<CommunityMember, $this>
     */
    public function member(): HasOne
    {
        return $this->hasOne(CommunityMember::class, 'user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'social_links' => 'array',
        ];
    }
}
