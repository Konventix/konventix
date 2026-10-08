<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The console row half of ADR-0015 for rows that belong to the **operator**,
 * not to a brand — `StripeSettings` and `BookkeepingSettings` (ADR-0058
 * point 2, ADR-0040). After the dispatcher has checked the capability (both
 * are operator-only), a person may write only their own operator's row: the
 * console scope must be resolved as an operator user *of that operator*. A
 * system actor always passes; an operator id of another instance's operator
 * is refused even for an operator user.
 */
trait ChecksConsoleOperator
{
    private function mayActOnOperator(Actor $actor, string $operatorId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $scope = app(ConsoleScope::class);

        return $operatorId !== '' && $scope->isOperatorUser() && $scope->operatorId() === $operatorId;
    }
}
