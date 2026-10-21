<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Cart\ShopProductCache;
use Konventix\Commerce\Data\ShopProductData;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Fulfillment\OperatorPickupAddress;
use Konventix\Commerce\Fulfillment\PickupPoints;
use Konventix\Commerce\Http\Controllers\Concerns\ReadsAsViewer;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Queries\PublishedProductsQuery;
use Konventix\Commerce\Tax\TaxCalculator;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * The brand's public shop (ADR-0047, Task 8), resolved on the brand's own
 * domain. The shop is on for every brand (ADR-0080): route middleware
 * only requires a resolved brand (`ensure-brand`), so an unknown host 404s
 * before either action runs.
 *
 * Dispatcher-only (ADR-0015): products are read through
 * `PublishedProductsQuery`, which carries the published + brand rule. The
 * shop is open to visitors, so a visitor reads as the `commerce:public`
 * system actor (`ReadsAsViewer`) and a signed-in person as themselves; both
 * see the same rows. Brand scoping stays `BelongsToBrand`'s global scope:
 * this is a brand host, so unlike the operator console nothing here escapes
 * it (ADR-0010).
 */
final class ShopController
{
    use ReadsAsViewer;

    public function __construct(
        private readonly MediaLibrary $media,
        private readonly TaxCalculator $taxCalculator,
        private readonly OperatorSettings $operatorSettings,
        private readonly SlotRegistry $slots,
        private readonly ShopProductCache $cache,
        private readonly PickupPoints $pickupPoints,
        private readonly OperatorPickupAddress $pickupAddress,
    ) {}

    public function index(Request $request, ActionDispatcher $dispatcher, BrandContext $brandContext): Response
    {
        $brandId = $this->brandId($brandContext);

        $products = $this->cache->withLiveStock(
            $this->cache->index($brandId, fn (): array => $this->indexSnapshot($request, $dispatcher, $brandContext, $brandId)),
        );

        return Inertia::render('shop/Index', [
            // The brand's own (#234): a public page prints no hardcoded
            // currency symbol, here or in a contributed offer's end price.
            'currency' => $this->operatorSettings->currencyForBrand($brandId),
            'products' => $products,
            // F5b (D-COM-28): where `pickup` goods are collected — asked only
            // when the page lists any, and never cached with the products.
            'pickupAddress' => $this->pickupAddressFor($brandId, $products),
            // What else this brand offers, from modules Commerce knows
            // nothing about (GitLab #240): Registration hangs its own types
            // here, exactly the way Commerce hangs `ShopLandingCard` off
            // Event's landing page, and the slot applies the per-brand
            // activation gate on the way out (ADR-0003 point 3). Commerce
            // never queries a registration table (ADR-0004).
            //
            // The props pass through untouched since #234: a contributor
            // asks Platform's `Pricing\EndPriceCalculator` for its own end
            // price, so this slot has no payload rule left to enforce.
            'slots' => $this->slots->for('shop.index')
                ->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])
                ->all(),
        ]);
    }

    /**
     * What the cache stores: the products as the shop shows them, read
     * through the dispatcher on a miss only (ADR-0015). Stock is overwritten
     * by `ShopProductCache::withLiveStock()` for every response.
     *
     * @return list<array<string, mixed>>
     */
    private function indexSnapshot(Request $request, ActionDispatcher $dispatcher, BrandContext $brandContext, string $brandId): array
    {
        // F5a: the shop is grouped by category (D-COM-33) — the categories
        // by position, products without one last, each group by name. Sorted
        // here on the loaded heading rather than in SQL: the keys are plain
        // values of rows already in hand, and the order is part of the cache.
        $products = $this->reader($request, $dispatcher)
            ->query(PublishedProductsQuery::class, $brandId)
            ->get()
            ->sortBy(static fn (Product $product): array => [
                $product->category === null ? 1 : 0,
                $product->category->position ?? 0,
                mb_strtolower($product->category->name ?? ''),
                (string) $product->category_id,
                mb_strtolower($product->name),
            ])
            ->values();

        $smallBusinessScheme = $this->smallBusinessScheme($brandContext);

        // F5b (D-COM-25): the pickup point of every event a
        // `pickup_at_event` product names, in one read.
        $pickupPoints = $this->pickupPoints->forEvents($brandId, array_values(array_unique(array_map(
            strval(...),
            $products->filter(static fn (Product $product): bool => $product->fulfillment_type->needsEvent() && $product->event_id !== null)
                ->pluck('event_id')
                ->all(),
        ))));

        // Every product's picture in one media lookup (0.24.0 spec §4d)
        // rather than one per product.
        $imageUrls = $this->media->urlsFor(array_values(array_unique(array_filter(
            $products->pluck('image_media_id')->all(),
            fn (?string $id): bool => $id !== null,
        ))), absolute: false);

        return array_values($products
            ->map(fn (Product $product): array => ShopProductData::ofModel(
                $product,
                $product->image_media_id === null ? null : ($imageUrls[$product->image_media_id] ?? null),
                $this->taxCalculator,
                $smallBusinessScheme,
                $product->event_id === null ? null : ($pickupPoints[$product->event_id] ?? null),
            )->toArray())
            ->all());
    }

    /**
     * Addressed by slug, not route-model binding, the same way `content.show`
     * and `policies.show` are: a plain string parameter is what lets
     * `tests/Feature/DryRunTest.php`'s per-route-name `slug` resolver tell
     * this route apart from those.
     */
    public function show(Request $request, ActionDispatcher $dispatcher, string $slug, BrandContext $brandContext): Response
    {
        $brandId = $this->brandId($brandContext);

        $cached = $this->cache->product($brandId, $slug, function () use ($request, $dispatcher, $brandContext, $brandId, $slug): ?array {
            /** @var Product|null $product */
            $product = $this->reader($request, $dispatcher)
                ->query(PublishedProductsQuery::class, $brandId)
                ->where('slug', $slug)
                ->first();

            return $product === null ? null : ShopProductData::ofModel(
                $product,
                $this->imageUrl($product),
                $this->taxCalculator,
                $this->smallBusinessScheme($brandContext),
                $product->fulfillment_type->needsEvent() && $product->event_id !== null
                    ? $this->pickupPoints->forEvent($brandId, $product->event_id)
                    : null,
            )->toArray();
        });

        abort_if($cached === null, 404);

        $products = $this->cache->withLiveStock([$cached]);

        return Inertia::render('shop/Show', [
            'currency' => $this->operatorSettings->currencyForBrand($brandId),
            'product' => $products[0],
            'pickupAddress' => $this->pickupAddressFor($brandId, $products),
        ]);
    }

    /**
     * The operator's §19 UStG election (ADR-0030), the only thing that can
     * move a public shop price's VAT: there is no billing party on this
     * surface, so reverse charge cannot apply. Read through Platform's
     * `OperatorSettings` doorway rather than any foreign Eloquent model,
     * exactly as `CartController` reads it for the cart's own preview.
     *
     * It goes into the calculation only. What the *label* may claim travels
     * back out on `ShopProductData::$smallBusinessScheme`, the treatment the
     * calculation actually resolved (#244) — a page prop beside the products
     * was a second copy of the same fact, and the landing card had to be
     * handed it separately to stay in step.
     */
    private function smallBusinessScheme(BrandContext $brandContext): bool
    {
        return $this->operatorSettings->sellerForBrand($this->brandId($brandContext))->smallBusinessScheme;
    }

    /**
     * The brand this shop belongs to. Never null in practice — the route
     * resolves on a brand host — but `BrandContext` answers null on the
     * admin host (ADR-0029), and a 404 is the honest answer there rather
     * than a type error two frames deeper.
     */
    private function brandId(BrandContext $brandContext): string
    {
        $brand = $brandContext->current();

        abort_if($brand === null, 404);

        return $brand->id;
    }

    /**
     * The operator's address, one line per part, when any of the products
     * is collected there (D-COM-28); empty otherwise, so a shop without such
     * goods asks nothing.
     *
     * @param  list<array<string, mixed>>  $products  `ShopProductData` arrays
     * @return list<string>
     */
    private function pickupAddressFor(string $brandId, array $products): array
    {
        foreach ($products as $product) {
            if (($product['fulfillmentType'] ?? null) === FulfillmentType::Pickup->value) {
                return $this->pickupAddress->linesFor($brandId);
            }
        }

        return [];
    }

    private function imageUrl(Product $product): ?string
    {
        return $product->image_media_id === null ? null : $this->media->urlFor($product->image_media_id, absolute: false);
    }
}
