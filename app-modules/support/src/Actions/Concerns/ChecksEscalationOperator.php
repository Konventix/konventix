<?php

declare(strict_types=1);

namespace Konventix\Support\Actions\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Support\Models\SupportEscalationGroup;

/**
 * The operator row half of ADR-0015 for the escalation settings (addendum
 * §4): after the dispatcher has checked `support.manage-escalation`, a person
 * may act only for the operator the request resolved — a group of another
 * operator, or a stage list named by another operator's id, is refused. A
 * system actor always passes. `OperatorContext` is scoped, so it is resolved
 * here at call time and never held (`.ai/rules/providers.md`).
 */
trait ChecksEscalationOperator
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
            if ($argument instanceof SupportEscalationGroup) {
                $operatorId = $argument->getAttributes()['operator_id'] ?? null;

                return $operatorId === null ? null : (string) $operatorId;
            }
        }

        return null;
    }
}
