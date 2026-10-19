<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceType;

/**
 * The category console's categories (ADR-0015 "Reads", addendum §2.3): the
 * list, the edit page and the finder of the update. The navigation entry
 * "Categories" names this Query.
 *
 * Argument `[0]`: the brand ULIDs to read, narrowed to the resolved console
 * scope — the bound the old controller lacked (§5 #2): a brand user no longer
 * lists or opens a sibling brand's categories, an operator user sees what
 * they saw. Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<ResourceType>
 */
final class ResourceTypesAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageResourceTypes;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return ResourceType::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
