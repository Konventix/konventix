<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Which brands the dashboard reads, and in which zone (console dashboards,
 * #503, addendum §7). `ConsoleScope::brandIds()` is a person's reach, not
 * their pick: an operator user with one brand picked still reaches every
 * brand. So the selection is the console pick (`ConsoleSelection`) when the
 * reach allows it, and the whole reach otherwise — "All brands", which only
 * an operator user can have (a brand user's pick is coerced to a held brand
 * by `ResolveConsoleScope`).
 *
 * The zone is the picked brand's (`BrandTimezones`, which Messaging binds to
 * the brand's mail-settings zone). Several brands share theirs if they have
 * one in common; otherwise the dashboard counts in UTC and says so.
 *
 * Bound scoped; reads the scope and the session at call time.
 */
final class DashboardSelection
{
    /**
     * @return list<string>
     */
    public function brandIds(): array
    {
        $scope = app(ConsoleScope::class);

        // Fail closed here, once for every card and the cache loop: a guest
        // scope reaches ALL brands (`ConsoleScope::brandIds()`), and an
        // unresolved one nothing a card may read or cache.
        if (! $scope->isResolved()) {
            return [];
        }

        $picked = app(ConsoleSelection::class)->brandId();

        return $picked !== null && $scope->allows($picked) ? [$picked] : $scope->brandIds();
    }

    public function isAllBrands(): bool
    {
        $scope = app(ConsoleScope::class);
        $picked = app(ConsoleSelection::class)->brandId();

        return $scope->allBrandsAllowed() && ($picked === null || ! $scope->allows($picked));
    }

    public function timezone(): string
    {
        $zones = app(BrandTimezones::class);
        $distinct = array_values(array_unique(array_map(
            fn (string $brandId): string => $zones->for($brandId),
            $this->brandIds(),
        )));

        return count($distinct) === 1 ? $distinct[0] : 'UTC';
    }
}
