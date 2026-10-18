<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Concerns\NarrowsToConsoleScope;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Quota;

/**
 * One quota, the finder of the quota console's save (addendum §2.3), behind
 * `registration.manage-quotas`. Argument `[0]`: brand ULIDs, narrowed to the
 * console scope; the caller pins the id.
 *
 * @implements Query<Quota>
 */
final class QuotaQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageQuotas;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return Quota::withoutBrandScope()->whereIn((new Quota)->qualifyColumn('brand_id'), $brandIds);
    }
}
