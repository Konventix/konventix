<?php

declare(strict_types=1);

namespace Konventix\Staffing\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Staffing\Concerns\NarrowsToConsoleScope;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\CrewMember;

/**
 * The crew list rows of the given brands (argument `[0]`: list of brand
 * ULIDs), the finder behind the crew matrix and its writes (#661). The caller
 * pins the event on top. Escapes `BrandScope` (ADR-0029). A reader's
 * capability: `view-roster`, like the board.
 *
 * @implements Query<CrewMember>
 */
final class CrewMembersQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewRoster;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return CrewMember::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
