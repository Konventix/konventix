<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\OnCallOverride;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The on-call exceptions of the roster page (#649 AP6), soonest first.
 * Operator-level and operator-only (`messaging.manage-notice-chains`):
 * argument `[0]` is the operator id; for a person it only reads when the
 * operator is the one the request resolved, so another operator's exception
 * is a 404. The page, its member search and the navigation entry ask this
 * Query's capability.
 *
 * @implements Query<OnCallOverride>
 */
final class OnCallRosterQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageNoticeChains;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $operatorId = $arguments[0] ?? null;

        if (! is_string($operatorId) || ($actor->type !== ActorType::System && $operatorId !== app(OperatorContext::class)->id())) {
            return OnCallOverride::query()->whereRaw('1 = 0');
        }

        return OnCallOverride::query()
            ->where('operator_id', $operatorId)
            ->orderBy('starts_at')
            ->orderBy('id');
    }
}
