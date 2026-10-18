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
use Konventix\Support\Models\SupportEscalationStage;

/**
 * The stage rows of the escalation settings page, in position order
 * (design 2026-10-15 §6). Operator-level and operator-only
 * (`support.manage-escalation`): argument `[0]` is the operator id, and for a
 * person it only reads when it is the operator the request resolved — another
 * operator's stages are simply absent. The page turns the rows into its read
 * model with `EscalationStages::hydrate()`. The member-search endpoint asks
 * `canQuery()` of this class, being part of the same page.
 *
 * @implements Query<SupportEscalationStage>
 */
final class EscalationSettingsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageEscalation;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $operatorId = $arguments[0] ?? null;

        if (! is_string($operatorId) || ($actor->type !== ActorType::System && $operatorId !== app(OperatorContext::class)->id())) {
            return SupportEscalationStage::query()->whereRaw('1 = 0');
        }

        return SupportEscalationStage::query()->where('operator_id', $operatorId)->orderBy('position');
    }
}
