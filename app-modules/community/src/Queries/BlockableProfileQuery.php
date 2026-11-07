<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Profiles\ModerationReach;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;

/**
 * The member row of one person on one brand, for a moderator who wants to
 * block it (#737): arguments are the brand id, then the person's account id or
 * the person's username (`null` for the id). The brand must be inside the
 * moderator's reach (`ModerationReach`: console scope, Community on), else
 * nothing: a brand this moderator does not reach knows nobody. A mistyped or
 * unknown person is nothing too (404), so a block never reads as done for
 * somebody who is not there.
 *
 * @implements Query<CommunityMember>
 */
final class BlockableProfileQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ModerateInteractions;
    }

    /**
     * @return Builder<CommunityMember>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandId = (string) ($arguments[0] ?? '');
        $members = CommunityMember::withoutBrandScope()->where('brand_id', $brandId);

        if (! app(ModerationReach::class)->allows($brandId)) {
            return $members->whereRaw('1 = 0');
        }

        if (is_string($arguments[1] ?? null)) {
            return $members->where('user_id', $arguments[1]);
        }

        $username = mb_strtolower(trim((string) ($arguments[2] ?? '')));

        return $members->whereIn('user_id', CommunityProfile::query()->select('id')->whereRaw('lower(username) = ?', [$username]));
    }
}
