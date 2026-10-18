<?php

declare(strict_types=1);

namespace Konventix\Admission\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * A Query is the only line of defence of a read (`query()` has no brand
 * guard), so Admission's console Queries narrow the brand ids a caller
 * passes to the resolved console scope themselves — Staffing's trait of the
 * same name, verbatim. A system actor (the door device, R6), and a request
 * whose scope is not resolved, read what they ask for.
 */
// @phpstan-ignore trait.unused (no console Query uses it yet; delete this line in the commit that adds the first `use NarrowsToConsoleScope;`)
trait NarrowsToConsoleScope
{
    /**
     * @param  list<string>  $brandIds
     * @return list<string>
     */
    private function withinScope(Actor $actor, array $brandIds): array
    {
        $scope = app(ConsoleScope::class);

        if ($actor->type === ActorType::System || ! $scope->isResolved()) {
            return $brandIds;
        }

        return array_values(array_filter($brandIds, fn (string $brandId): bool => $scope->allows($brandId)));
    }
}
