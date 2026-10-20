<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The finder of the console's version writes (step-5 Task 6
 * ruling 1): the hatch's rows — for a brand user their own brands' texts
 * only, so an operator-wide or a sibling's row answers 404 as before; for an
 * operator user every row. The write's own capability and R60 row rule are
 * the Action's.
 *
 * @implements Query<PolicyVersion>
 */
final class PolicyVersionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewPolicies;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return PolicyVersion::withoutBrandScope();
    }
}
