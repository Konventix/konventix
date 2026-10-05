<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * A signed-in person's own membership row on this brand (#110, spec D2): a
 * participant read, so the capability is "any signed-in user" and the row
 * scope — the actor's own id, through the ambient `BrandScope` — is the
 * authorization. The block lives on this row (per brand); the handle is
 * selected from the operator-wide profile as `username`.
 *
 * @implements Query<CommunityMember>
 */
final class OwnMembershipQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * @return Builder<CommunityMember>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return CommunityMember::query()
            ->where('user_id', $actor->id)
            ->addSelect('community_members.*')
            ->addSelect(['username' => CommunityProfile::query()
                ->select('username')
                ->whereColumn('community_profiles.id', 'community_members.user_id')]);
    }
}
