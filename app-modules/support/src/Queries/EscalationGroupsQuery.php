<?php

declare(strict_types=1);

namespace Konventix\Support\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Models\SupportEscalationGroup;

/**
 * An operator's escalation groups (#495), by name case-insensitively: the
 * settings page's list and the finder behind the group routes. Argument `[0]`
 * is the operator id; for a person it only reads when it is the operator the
 * request resolved, so another operator's group is absent and the route's
 * `firstOrFail()` answers 404. The page turns the rows into its read model
 * with `EscalationGroups::describe()`.
 *
 * @implements Query<SupportEscalationGroup>
 */
final class EscalationGroupsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageEscalation;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $operatorId = $arguments[0] ?? null;

        if (! is_string($operatorId) || ($actor->type !== ActorType::System && $operatorId !== app(OperatorContext::class)->id())) {
            return SupportEscalationGroup::query()->whereRaw('1 = 0');
        }

        return SupportEscalationGroup::query()
            ->where('operator_id', $operatorId)
            ->orderByRaw('lower(name)')
            ->orderBy('name');
    }
}
