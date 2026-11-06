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
 * The profiles blocked on the brands inside the console scope, newest block
 * first (#110). One row per person and brand (the member row), carrying the
 * handle and display name from the operator-wide profile as selected columns.
 *
 * @implements Query<CommunityMember>
 */
final class HiddenProfilesQuery implements Query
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
        $reach = app(ModerationReach::class)->brandIds() ?? [];

        // The token API narrows to the brand of its path (#737).
        if (is_string($arguments[0] ?? null)) {
            $reach = array_values(array_intersect($reach, [$arguments[0]]));
        }

        $profiles = fn (string $column) => CommunityProfile::query()
            ->select($column)
            ->whereColumn('community_profiles.id', 'community_members.user_id');

        return CommunityMember::withoutBrandScope()
            ->whereIn('brand_id', $reach)
            ->whereNotNull('hidden_at')
            ->addSelect('community_members.*')
            ->addSelect(['username' => $profiles('username'), 'display_name' => $profiles('display_name')])
            ->orderByDesc('hidden_at')
            ->orderBy('id');
    }
}
