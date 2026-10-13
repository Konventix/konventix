<?php

declare(strict_types=1);

namespace Konventix\Platform\Slots;

use Closure;
use Illuminate\Support\Collection;
use JsonException;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Modules\BrandFeatures;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * Enforcement point 3 of 4 for per-brand module activation (ADR-0003).
 *
 * A UI slot is a named extension point in a page or layout that modules can
 * contribute components to without the page knowing they exist. Registration is
 * unconditional at boot; the gate is applied when a slot is rendered.
 *
 * Contributions carry the Vue component name and its props — resolved through
 * the module's own `resources/js/`, never a hardcoded path in the shell.
 *
 * Props come in two shapes, for two kinds of slot. An admin card that fetches
 * its own numbers needs none, so it passes a literal array. A contribution to
 * a *public* page cannot work that way: a visitor's first paint must already
 * carry the call to action, and a client-side fetch would leave the page
 * without one until the request lands. Such a contribution passes a closure,
 * which the rendering controller resolves with the page's context — that is
 * the module computing its own props, in its own module, at render time. The
 * caller still knows nothing about what comes back.
 *
 * A contribution may also carry a per-brand feature (ADR-0047) — a second,
 * finer-grained gate for the module that has no module activation to hide
 * behind, applied the same way and after the module filter.
 *
 * Holds only boot-time registrations, so a long-lived Octane worker may share
 * this singleton across requests; `BrandContext` is scoped, not singleton, so
 * it is resolved at call time in `for()` rather than constructor-injected —
 * the same pattern `BlockRegistry::resolveActive()` uses.
 */
class SlotRegistry
{
    /** @var array<string, array<int, array{module: string, component: string, props: array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>, order: int, feature: string|null}>> */
    private array $slots = [];

    public function __construct(private readonly ModuleGate $gate) {}

    /**
     * @param  array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>  $props
     */
    public function add(
        string $slot,
        string $module,
        string $component,
        array|Closure $props = [],
        int $order = 100,
        ?string $feature = null,
    ): void {
        $this->slots[$slot][] = [
            'module' => $module,
            'component' => $component,
            'props' => $props,
            'order' => $order,
            'feature' => $feature,
        ];
    }

    /**
     * Contributions to a slot that are active for the current brand, with
     * every closure prop-bag resolved against `$context`.
     *
     * Resolution happens after the activation filter on purpose: a closure
     * belonging to a module this brand has switched off must never run, and
     * it is the only thing standing between an inactive module and a query
     * against tables the brand does not use.
     *
     * @param  array<string, mixed>  $context
     * @return Collection<int, array{module: string, component: string, props: array<string, mixed>, order: int, feature: string|null}>
     */
    public function for(string $slot, array $context = []): Collection
    {
        // Resolved here, not captured in the constructor: BrandContext is
        // scoped per request, and this registry is a singleton that outlives
        // it under Octane.
        $brand = app(BrandContext::class)->current();

        // PHPStan false positive on the return below: Collection's TValue is
        // a non-covariant template, and its invariance check rejects this
        // array shape — identical to the declared return type — purely
        // because the `feature` field is nullable. Confirmed by elimination
        // against several equivalent rewrites; the same shape with `feature`
        // typed non-nullable passes cleanly.
        // @phpstan-ignore return.type
        return Collection::make($this->slots[$slot] ?? [])
            ->filter(fn (array $entry): bool => $this->gate->isActive($entry['module']))
            ->filter(fn (array $entry): bool => $entry['feature'] === null
                || ($brand !== null && app(BrandFeatures::class)->active($brand, $entry['feature'])))
            ->sortBy('order')
            ->map(fn (array $entry, int $index): array => [
                'module' => $entry['module'],
                'component' => $entry['component'],
                'props' => $entry['props'] instanceof Closure
                    ? $this->resolveProps($slot, $index, $entry['props'], $context)
                    : $entry['props'],
                'order' => $entry['order'],
                'feature' => $entry['feature'],
            ])
            ->values();
    }

    /**
     * Runs a closure prop-bag, at most once per request for the same slot,
     * contribution, context and viewer.
     *
     * Only the closure's result is remembered; the module and feature filters
     * above run on every call, so activating a module mid-request still shows
     * its contribution. The key carries everything a contribution may read
     * besides the context: the ambient brand, the signed-in user, the
     * permission team and the console's active brand. A context that is not
     * plain data (a model, an object) cannot be keyed and is never memoised.
     * Nothing here outlives the request: `RequestMemo` is scoped.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $props
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function resolveProps(string $slot, int $index, Closure $props, array $context): array
    {
        if (! $this->isPlainData($context)) {
            return $props($context);
        }

        $viewer = auth()->id();
        $scope = app(ConsoleScope::class);

        try {
            $fingerprint = json_encode([
                $context,
                app(BrandContext::class)->id(),
                $viewer === null ? null : (string) $viewer,
                app(PermissionRegistrar::class)->getPermissionsTeamId(),
                $scope->kind(),
                $scope->activeBrandId(),
                app()->getLocale(),
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // Invalid UTF-8, NaN or INF in a context: it cannot be keyed.
            return $props($context);
        }

        $key = 'slots:'.$slot.':'.$index.':'.hash('xxh128', $fingerprint);

        /** @var array<string, mixed> */
        return app(RequestMemo::class)->remember($key, fn (): array => $props($context));
    }

    private function isPlainData(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! $this->isPlainData($item)) {
                    return false;
                }
            }

            return true;
        }

        return $value === null || is_scalar($value);
    }

    /**
     * Every slot name that has at least one registered contribution.
     *
     * @return array<int, string>
     */
    public function names(): array
    {
        return array_keys($this->slots);
    }
}
