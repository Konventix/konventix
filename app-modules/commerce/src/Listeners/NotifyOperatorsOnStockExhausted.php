<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Commerce\Enums\OperationsNoticeKind;
use Konventix\Commerce\Events\StockExhausted;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Notices\OperationsNotices;
use Konventix\Commerce\Operations\AdminUrl;
use Konventix\Messaging\Sending\ResolveBrandTimezone;

/**
 * ADR-0048 point 3: Commerce owns `StockExhausted`, so it tells whoever can
 * do something about it — since 0.37.0 by raising `commerce.stock-exhausted`
 * on Messaging's chains (D-NTF-09, #649 AP5), on the shared
 * `commerce.operations` topic (`CommerceServiceProvider::registerMessageTopics()`),
 * instead of paging every `commerce.manage-products` holder on the brand.
 *
 * Dedupe key `stock-exhausted:{variantId}:{date}`, the date in the brand's
 * zone: a variant that sells out, is restocked and sells out again the same
 * day is one notice; the next day it is news again.
 *
 * The admin edit link is absolute through `Operations\AdminUrl`: only
 * Platform's `Brand`/`Role`/`Permission` models and its non-model classes
 * are allowed cross-module (ADR-0004's global constraint), so
 * `Operator::$admin_host` is reached through
 * `OperatorSettings::adminBaseUrlForBrand()` — the same sanctioned doorway
 * `sellerForBrand()`/`contactEmailForBrand()` already use — never the
 * `Operator` model directly, and `config('app.url')` stands in when the
 * operator has no `admin_host` yet (never a bare path, Task 9 of the
 * 2026-09-21 bugfix round).
 */
final class NotifyOperatorsOnStockExhausted
{
    public function __construct(
        private readonly OperationsNotices $notices,
        private readonly AdminUrl $adminUrl,
        private readonly ResolveBrandTimezone $brandTimezone,
    ) {}

    public function handle(StockExhausted $event): void
    {
        $product = Product::withoutBrandScope()->find($event->productId);

        if ($product === null) {
            return;
        }

        $variant = ProductVariant::withoutBrandScope()->find($event->variantId);

        // Mirrors AddProductToCart's own line-label convention: a single
        // implicit variant (no label) names the product alone.
        $productLabel = $variant?->label === null
            ? $product->name
            : "{$product->name} – {$variant->label}";

        $title = "Ausverkauft: {$productLabel}";
        $url = $this->adminUrl->to($event->brandId, 'admin.products.edit', ['product' => $event->productId]);

        $day = CarbonImmutable::parse($event->exhaustedAt)->setTimezone($this->brandTimezone->handle($event->brandId))->toDateString();

        $this->notices->raiseNotice(
            OperationsNoticeKind::StockExhausted,
            $event->brandId,
            $event->variantId,
            "{$event->variantId}:{$day}",
            $title,
            "{$productLabel} ist ausverkauft und kann nicht mehr bestellt werden.",
            $url,
        );
    }
}
