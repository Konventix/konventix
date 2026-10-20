<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for Messaging's operator-level settings (#562:
 * the operator's bounce mailbox; ADR-0015 amendment R60). After the
 * dispatcher checked the capability — which brand admins hold too — a person
 * must act from a resolved console scope as an operator user. One operator
 * per instance, so there is no operator id to compare. A system actor passes.
 * Identity's concern of the same name is not imported (ADR-0004).
 */
trait ActsAsConsoleOperator
{
    private function mayActAsOperator(Actor $actor): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $scope = app(ConsoleScope::class);

        return $scope->isResolved() && $scope->isOperatorUser();
    }
}
