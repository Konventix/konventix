<?php

declare(strict_types=1);

namespace Konventix\Platform\Navigation;

use Illuminate\Support\Collection;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\BrandFeatures;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleModuleActivation;

/**
 * Enforcement point 2 of 4 for per-brand module activation (ADR-0003), and
 * one of the two enforcement points for per-brand features with no module
 * behind them (ADR-0047).
 *
 * Modules register entries from their own ServiceProvider at boot,
 * unconditionally. Filtering by what is active for the current brand happens
 * here, at render time — so a module never inspects feature state to decide
 * whether to register.
 *
 * Holds only boot-time registrations, so a long-lived Octane worker may share
 * this singleton across requests; `BrandContext` is scoped, not singleton, so
 * it is resolved at call time in `visible()` rather than constructor-injected
 * — the same pattern `BlockRegistry::resolveActive()` uses.
 *
 * An entry's optional badge count (D-SUP-13) obeys the same rule from the
 * other end: it is registered as a closure and resolved only when the entry
 * is serialised for one request (`NavigationItem::toArray()`), so nothing
 * here ever counts anything at boot and a worker cannot pin one request's
 * number into the next.
 */
class NavigationRegistry
{
    /** @var array<int, NavigationItem> */
    private array $items = [];

    public function __construct(private readonly ModuleGate $gate) {}

    public function add(NavigationItem ...$items): void
    {
        foreach ($items as $item) {
            $this->items[] = $item;
        }
    }

    /**
     * Entries visible for the current context, in display order. Brand- and
     * account-area entries gate on module activation for the current brand.
     * Admin-area entries (ADR-0029) have no brand on the admin host to gate
     * on, so a gateable module's entry asks `ConsoleModuleActivation`
     * instead (#420): on for the console selection's brand, or for at least
     * one brand of the console scope when nothing is selected. Entries of
     * non-gateable modules and operator-level pages (`operatorLevel`) rely
     * on their capability alone.
     *
     * @return Collection<int, NavigationItem>
     */
    public function visible(string $area = NavigationItem::AREA_BRAND): Collection
    {
        // Resolved here, not captured in the constructor: BrandContext (and
        // ConsoleModuleActivation below) are scoped per request, and this
        // registry is a singleton that outlives them under Octane.
        $brand = app(BrandContext::class)->current();
        // Asked once for the whole list rather than per entry: one cache
        // read. An entry added after the map was cached (a test's runtime
        // registration) falls back to asking directly.
        $flags = $area === NavigationItem::AREA_ADMIN ? [] : $this->brandFlags($brand);

        return Collection::make($this->items)
            ->filter(fn (NavigationItem $item): bool => $item->area === $area)
            // Capability first: it is answered from memory, while the module
            // check below reads brands and Pennant per scoped brand. An entry
            // that names the Query of its page is shown by that Query's
            // capability (ADR-0015); one that does not keeps its `permission`
            // until 5b removes the field.
            ->filter(fn (NavigationItem $item): bool => $item->query !== null
                ? app(ActionDispatcher::class)->canQuery($item->query)
                : $item->permission === null || (($principal = auth()->user()) !== null && Actor::fromPrincipal($principal)->can($item->permission)))
            ->filter(fn (NavigationItem $item): bool => $area === NavigationItem::AREA_ADMIN
                ? $item->operatorLevel || app(ConsoleModuleActivation::class)->isActive($item->module)
                : $flags['module:'.$item->module] ?? $this->gate->isActive($item->module))
            ->filter(fn (NavigationItem $item): bool => $item->feature === null
                || ($brand !== null && ($flags['feature:'.$item->feature] ?? app(BrandFeatures::class)->active($brand, $item->feature))))
            // ADR-0080: last, because it is the only filter that may query —
            // everything cheaper has already narrowed the list.
            ->filter(fn (NavigationItem $item): bool => $item->isVisible())
            // Equal-`order` entries tie-break on registration order, not the
            // label: `$key` is the position `add()` gave the item in
            // `$items`, which `filter()` preserves untouched (#338) — a
            // label is a translation key a copy edit can reword, and two
            // entries whose keys sort the other way than their English
            // labels must still land in the order they were registered in.
            ->sortBy(fn (NavigationItem $item, int $key): array => [$item->order, $key])
            ->values();
    }

    /**
     * Module activation and feature state for every brand- and account-area
     * entry, per brand — the Pennant reads `visible()` would otherwise make
     * on every request, cached in `BrandCache` (0.24.0 §4a) as a plain
     * `name => bool` map and bumped on every Pennant write
     * (`InvalidateBrandCache`). Capabilities and the entries' own visibility
     * checks are per viewer and stay outside. No brand, no flags: nothing
     * gated is active then, the same answer `ModuleGate` gives.
     *
     * @return array<string, bool>
     */
    private function brandFlags(?Brand $brand): array
    {
        if ($brand === null) {
            return $this->flags();
        }

        /** @var array<string, bool> */
        return app(BrandCache::class)->remember($brand->getKey(), 'nav-flags', fn (): array => $this->flags($brand));
    }

    /**
     * @return array<string, bool>
     */
    private function flags(?Brand $brand = null): array
    {
        $flags = [];

        foreach ($this->items as $item) {
            if ($item->area === NavigationItem::AREA_ADMIN) {
                continue;
            }

            $flags['module:'.$item->module] ??= $this->gate->isActive($item->module);

            if ($item->feature !== null) {
                $flags['feature:'.$item->feature] ??= $brand !== null && app(BrandFeatures::class)->active($brand, $item->feature);
            }
        }

        return $flags;
    }

    /**
     * Everything registered, gated or not. For diagnostics only — never render
     * from this.
     *
     * @return Collection<int, NavigationItem>
     */
    public function all(): Collection
    {
        return Collection::make($this->items);
    }
}
