<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Concerns\ReadsApiVisiblePolicies;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\Policy;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * Token API: the policies a token may create, rename and draft versions of
 * (step-5 Task 6 ruling 2). Carries the route's capability, so a token
 * without it gets 403 before any lookup.
 *
 * @implements Query<Policy>
 */
final class ManagedPoliciesQuery implements Query
{
    use ReadsApiVisiblePolicies;

    public static function capability(): BackedEnum
    {
        return Permission::ManagePolicies;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return $this->visiblePolicies();
    }
}
