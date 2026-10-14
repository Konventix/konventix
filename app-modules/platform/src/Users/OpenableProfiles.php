<?php

declare(strict_types=1);

namespace Konventix\Platform\Users;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The caller-side half of `ProfileLinks`: nothing is openable while Community
 * is off for the brand or not installed, otherwise Community's batch answer.
 * Returns the ids as a set (`id => true`) so a row's lookup is `isset()`.
 */
final class OpenableProfiles
{
    /**
     * @param  array<int, string|null>  $userIds
     * @return array<string, true>
     */
    public static function among(array $userIds, ?Authenticatable $viewer, bool $communityActive): array
    {
        $ids = array_values(array_unique(array_filter($userIds)));

        if (! $communityActive || $ids === [] || ! app()->bound(ProfileLinks::class)) {
            return [];
        }

        return array_fill_keys(app(ProfileLinks::class)->openable($ids, $viewer), true);
    }
}
