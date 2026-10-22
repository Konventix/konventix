<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\PlanViewPreset;

/**
 * The saved views of the organiser's plan view (D-RES-03): the list under
 * the viewpoint select and the finder the rename and delete endpoints go
 * through before the Action checks who the preset belongs to. `view-resources`
 * like the page; saving, renaming and deleting are Actions with their own
 * row rule.
 *
 * Argument `[0]`: the brand ULIDs to read, narrowed to the resolved console
 * scope. Escapes `BrandScope` (ADR-0029). Oldest first, so a list keeps its
 * order as views are added.
 *
 * @implements Query<PlanViewPreset>
 */
final class PlanViewPresetsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return PlanViewPreset::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
