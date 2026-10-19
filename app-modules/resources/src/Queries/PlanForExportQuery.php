<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Plan;

/**
 * The finder of the console's plan download (R14, #385): the same plans as
 * `PlansAdminQuery`, behind `view-resources` — the capability the token API's
 * document already needed. Plan geometry carries no personal data, so a
 * viewer may download what a planner designed. Argument `[0]`: the brand
 * ULIDs to read, narrowed to the resolved console scope. Escapes
 * `BrandScope` (ADR-0029).
 *
 * @implements Query<Plan>
 */
final class PlanForExportQuery implements Query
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

        return Plan::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
