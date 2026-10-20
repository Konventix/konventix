<?php

declare(strict_types=1);

namespace Konventix\Platform\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Narrows brand ids a Platform console Query is asked about to the console scope (step-5 R64).
 * A Query is the only line of defence of a read (`query()` has no brand
 * guard), so it narrows the brand ids a caller passes to the resolved
 * console scope itself, the way Registration's console Queries do (step 3
 * addendum §3.2). A system actor, and a request whose scope is not resolved,
 * read what they ask for.
 */
// @phpstan-ignore trait.unused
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
     * The brands a console list reads. An **empty list means the whole
     * console scope**: the scope's brand ids for a person, no restriction
     * (`null`) for a system actor or an unresolved scope. A given list is
     * narrowed to the scope; a sibling brand's id leaves nothing to read.
     *
     * @param  list<string>  $brandIds
     * @return list<string>|null `null` = every brand
     */
    private function brandsToRead(Actor $actor, array $brandIds): ?array
    {
        if ($brandIds !== []) {
            return $this->withinScope($actor, $brandIds);
        }

        $scope = app(ConsoleScope::class);

        return ($actor->type === ActorType::System || ! $scope->isResolved()) ? null : $scope->brandIds();
    }
}
