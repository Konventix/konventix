<?php

declare(strict_types=1);

namespace Konventix\Competition\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * A Query is the only line of defence of a read (`query()` has no brand
 * guard), so Competition's console Queries narrow the brand ids a caller
 * passes to the resolved console scope themselves — Resources' concern of
 * the same name, not an import (ADR-0004). A system actor, and a request
 * whose scope is not resolved, read what they ask for. An empty list reads
 * nothing.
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

        if ($actor->type === ActorType::System || ! $scope->isResolved()) {
            return $brandIds;
        }

        return array_values(array_filter($brandIds, fn (string $brandId): bool => $scope->allows($brandId)));
    }

    /**
     * Argument `[0]` as a list of brand ids, whatever the caller passed.
     *
     * @param  array<int|string, mixed>  $arguments
     * @return list<string>
     */
    private function brandIdsArgument(array $arguments): array
    {
        $brandIds = $arguments[0] ?? [];

        return is_array($brandIds) ? array_values(array_map(strval(...), $brandIds)) : [];
    }
}
