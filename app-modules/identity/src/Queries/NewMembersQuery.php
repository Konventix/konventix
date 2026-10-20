<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;

/**
 * The memberships the new-members card counts (step-5 §6): of the given
 * brands (argument 0), narrowed to the console scope (fail-closed:
 * a person whose scope is not resolved reads nothing).
 *
 * @implements Query<BrandMembership>
 */
final class NewMembersQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewUsers;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $brandIds = $this->withinScope($actor, $brandIds);

        return BrandMembership::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
