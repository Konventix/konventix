<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\OperatorContext;

/**
 * An operator's notice groups, by name (#649 AP3). Operator-only, like the
 * chains they serve: argument `[0]` is the operator id, honoured for a person
 * only when it is the operator the request resolved. The group endpoints find
 * a group through this Query first, so another operator's group is a 404.
 *
 * @implements Query<NoticeGroup>
 */
final class NoticeGroupsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageNoticeChains;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $operatorId = $arguments[0] ?? null;

        if (! is_string($operatorId) || ($actor->type !== ActorType::System && $operatorId !== app(OperatorContext::class)->id())) {
            return NoticeGroup::query()->whereRaw('1 = 0');
        }

        return NoticeGroup::query()
            ->where('operator_id', $operatorId)
            ->orderByRaw('lower(name)')
            ->orderBy('name');
    }
}
