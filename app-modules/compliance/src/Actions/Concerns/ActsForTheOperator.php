<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for data-subject requests (step-5 R62): the
 * operator is the data controller, so the operations are the operator's — a
 * person or token acts from the operator's console scope. Their capabilities
 * are operator-only besides (`Permission::operatorOnly()`). System actors
 * pass.
 */
trait ActsForTheOperator
{
    private function mayActForTheOperator(Actor $actor): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $scope = app(ConsoleScope::class);

        return $scope->isResolved() && $scope->allBrandsAllowed();
    }
}
