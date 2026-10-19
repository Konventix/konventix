<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for Identity's operator-level settings — the
 * sign-in providers (#533) and the console OIDC settings (sub-project B).
 * After the dispatcher has checked the (operator-only) capability, a person
 * must act from a resolved console scope as an operator user; one operator
 * per instance, so there is no operator id to compare (contrast Commerce's
 * `ChecksConsoleOperator`). A system actor always passes.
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
