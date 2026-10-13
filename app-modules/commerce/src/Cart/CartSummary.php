<?php

declare(strict_types=1);

namespace Konventix\Commerce\Cart;

use Illuminate\Http\Request;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Platform\Brands\BrandContext;
use WeakMap;

/**
 * The shared `cart.count` Inertia prop's own doorway (ADR-0047, Task 11):
 * `HandleInertiaRequests` calls `countFor()` on every request rather than
 * knowing what a cart is — the host layer may not import
 * `Konventix\Commerce\*` domain data, only resolve a service by name
 * (`tests/Unit/ArchitectureTest.php`'s dependency check only flags a real
 * type-hinted dependency — extends/implements/param/return/property types —
 * never a plain `use` import resolved through `app()`, which is exactly
 * the pattern `HandleInertiaRequests` already uses for Platform's own
 * registries).
 *
 * Zero for a guest or off the brand host entirely — the cart exists on
 * every brand (ADR-0080), so the count is the person's live lines.
 *
 * `BrandContext` is resolved at call time (`app(BrandContext::class)
 * ->current()`), never constructor-injected (`.ai/rules/providers.md`): it
 * is a `scoped()` binding, and this class has no singleton binding of its
 * own today — but constructor-injecting a scoped dependency is exactly the
 * trap that bites the moment one is added later, pinning the first
 * request's brand into an Octane worker for good. Resolving inside the
 * method that needs it is the pattern `BlockRegistry::resolveActive()`
 * established first.
 *
 * Bound scoped (CommerceServiceProvider); the count is memoised in a WeakMap
 * keyed by the request object, so the memo cannot outlive its request, not
 * even in a test's shared container (0.24.2 B10). The count is volatile and
 * is never cached across requests.
 */
final class CartSummary
{
    /** @var WeakMap<Request, array<string, int>> counted once per request object, gone with it */
    private WeakMap $counts;

    public function __construct()
    {
        $this->counts = new WeakMap;
    }

    /**
     * How long a cart holds what is in it (ADR-0047), for the hint shown
     * before something is added (#182). Shared with every page so the
     * Registration form need not know Commerce (ADR-0004).
     */
    public function holdMinutes(): int
    {
        return Cart::LIFETIME_MINUTES;
    }

    public function countFor(Request $request): int
    {
        $brand = app(BrandContext::class)->current();

        if ($brand === null) {
            return 0;
        }

        $user = $request->user();

        if ($user === null) {
            return 0;
        }

        $userId = (string) $user->getAuthIdentifier();
        $key = $brand->getKey().':'.$userId;
        $known = $this->counts[$request] ?? [];

        if (isset($known[$key])) {
            return $known[$key];
        }

        // One query rather than the cart and then its lines (0.24.0 §4d), and
        // asked once per request: the badge and the nav entry share it.
        $count = CartLine::query()
            ->whereNull('removed_at')
            ->whereIn('cart_id', Cart::query()
                ->open()
                ->where('payer_user_id', $userId)
                ->limit(1)
                ->select('id'))
            ->count();

        $known[$key] = $count;
        $this->counts[$request] = $known;

        return $count;
    }
}
