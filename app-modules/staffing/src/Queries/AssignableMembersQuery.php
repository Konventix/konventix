<?php

declare(strict_types=1);

namespace Konventix\Staffing\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Staffing\Concerns\NarrowsToConsoleScope;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;

/**
 * The assign picker's member search (design §4.4): up to 20 members of one
 * brand (argument `[0]`: the brand ULID) whose name, handle or email matches
 * the term (argument `[1]`), by display name. Email is searched, never
 * selected by the caller. An empty term matches nobody — the picker waits
 * for input — but the capability check still ran. `LIKE` metacharacters in
 * the term are escaped. A lead's read: `manage-assignments`.
 *
 * @implements Query<StafferProfile>
 */
final class AssignableMembersQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageAssignments;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandId = (string) ($arguments[0] ?? '');
        $term = trim((string) ($arguments[1] ?? ''));

        $members = StafferMembership::withoutBrandScope()->whereIn('brand_id', $this->withinScope($actor, [$brandId]))->select('user_id');
        $profiles = StafferProfile::query()->whereIn('id', $members);

        if ($term === '') {
            return $profiles->whereRaw('1 = 0');
        }

        $pattern = '%'.addcslashes($term, '\\%_').'%';

        return $profiles
            ->where(fn ($query) => $query
                ->where('display_name', 'ilike', $pattern)
                ->orWhere('username', 'ilike', $pattern)
                ->orWhere('email', 'ilike', $pattern))
            ->orderBy('display_name')
            ->limit(20);
    }
}
