<?php

declare(strict_types=1);

namespace Konventix\Resources\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * A Query is the only line of defence of a read (`query()` has no brand
 * guard), so it narrows the brand ids a caller passes to the resolved
 * console scope itself, the way Registration's and Staffing's console
 * Queries do (addendum §2.3). A system actor reads what it asks for; a person whose scope is not resolved reads nothing (fail closed).
 */
trait NarrowsToConsoleScope
{
    /**
     * @param  list<string>  $brandIds
     * @return list<string>
     */
    private function withinScope(Actor $actor, array $brandIds): array
    {
        $scope = app(ConsoleScope::class);

        if ($actor->type === ActorType::System) {
            return $brandIds;
        }

        // Fail closed: a person whose scope is not resolved reads nothing.
        if (! $scope->isResolved()) {
            return [];
        }

        return array_values(array_filter($brandIds, fn (string $brandId): bool => $scope->allows($brandId)));
    }
}
