<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions\Concerns;

use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The operator row half of ADR-0015 for the notice chains (Support's
 * `ChecksEscalationOperator`, generalised): after the dispatcher has checked
 * `messaging.manage-notice-chains`, a person may act only for the operator
 * the request resolved. A system actor always passes. `OperatorContext` is
 * scoped, so it is resolved at call time and never held.
 */
trait ChecksNoticeChainOperator
{
    private function mayActForOperator(Actor $actor, ?string $operatorId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $current = app(OperatorContext::class)->id();

        return $operatorId !== null && $operatorId !== '' && $current !== null && $operatorId === $current;
    }

    /**
     * The `operator_id` of the first group among the arguments, read raw.
     *
     * @param  array<int|string, mixed>  $arguments
     */
    private function operatorOfGroup(array $arguments): ?string
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof NoticeGroup) {
                $operatorId = $argument->getAttributes()['operator_id'] ?? null;

                return $operatorId === null ? null : (string) $operatorId;
            }
        }

        return null;
    }
}
