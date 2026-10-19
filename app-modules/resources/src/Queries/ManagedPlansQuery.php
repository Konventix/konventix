<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Plan;

/**
 * The finder of `POST /plans/{plan}:publish` (§5 #3): the plans of the
 * token's own brand behind the route's capability (`manage-plans`), so a
 * token without it gets 403 for an unknown plan id too. `PlansQuery` stays
 * the read of the document (`view-resources`). Brand scope comes from the
 * ambient API brand.
 *
 * @implements Query<Plan>
 */
final class ManagedPlansQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManagePlans;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Plan::query();
    }
}
