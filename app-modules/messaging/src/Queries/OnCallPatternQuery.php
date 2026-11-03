<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\OnCallSlot;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The weekly on-call pattern of the roster page (#649 AP6), in weekday and start order.
 * Operator-level and operator-only (`messaging.manage-notice-chains`):
 * argument `[0]` is the operator id; for a person it only reads when the
 * operator is the one the request resolved, so another operator's exception
 * is simply absent. The roster page asks it for the slots.
 *
 * @implements Query<OnCallSlot>
 */
final class OnCallPatternQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageNoticeChains;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $operatorId = $arguments[0] ?? null;

        if (! is_string($operatorId) || ($actor->type !== ActorType::System && $operatorId !== app(OperatorContext::class)->id())) {
            return OnCallSlot::query()->whereRaw('1 = 0');
        }

        return OnCallSlot::query()
            ->where('operator_id', $operatorId)
            ->orderBy('weekday')
            ->orderBy('starts_at_time')
            ->orderBy('ends_at_time')
            ->orderBy('id');
    }
}
