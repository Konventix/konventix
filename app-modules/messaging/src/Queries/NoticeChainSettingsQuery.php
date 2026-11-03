<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The stage rows of the notice chains page (#649 AP3), in position order.
 * Operator-level and operator-only (`messaging.manage-notice-chains`):
 * argument `[0]` is the operator id and `[1]` the notice type key (all types
 * when omitted); for a person it only reads when the operator is the one the
 * request resolved — another operator's chains are simply absent. The page
 * turns the rows into its read model with `ChainStages::hydrate()`; the
 * member search and the navigation entry ask this Query's capability.
 *
 * @implements Query<ChainStage>
 */
final class NoticeChainSettingsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageNoticeChains;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $operatorId = $arguments[0] ?? null;
        $type = $arguments[1] ?? null;

        if (! is_string($operatorId) || ($actor->type !== ActorType::System && $operatorId !== app(OperatorContext::class)->id())) {
            return ChainStage::query()->whereRaw('1 = 0');
        }

        return ChainStage::query()
            ->where('operator_id', $operatorId)
            ->when(is_string($type), fn (Builder $query) => $query->where('notice_type', $type))
            ->orderBy('notice_type')
            ->orderBy('position');
    }
}
