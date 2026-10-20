<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The finder of the console's binding writes (step-5 Task 6
 * ruling 1): the hatch's rows — for a brand user their own brands' texts
 * only, so an operator-wide or a sibling's row answers 404 as before; for an
 * operator user every row. The write's own capability and R60 row rule are
 * the Action's.
 *
 * @implements Query<PolicyBinding>
 */
final class PolicyBindingsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewPolicies;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        // Fail closed: the hatch narrows only a brand user, so a person whose
        // scope is not resolved would otherwise read every row.
        if ($actor->type !== ActorType::System && ! app(ConsoleScope::class)->isResolved()) {
            return PolicyBinding::withoutBrandScope()->whereRaw('false');
        }

        return PolicyBinding::withoutBrandScope();
    }
}
