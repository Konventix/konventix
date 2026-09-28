<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Models\Order;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Models\Brand;

/**
 * The payer's landing pages on the brand's own host, for a mail sent from a
 * queue worker or the admin host where `route()` alone would name the wrong
 * host. The one copy of the resolution the Commerce mail listeners used to
 * each do privately (`SendOrderConfirmationOnOrderPlaced`,
 * `SendPaymentReversedMailOnPaymentReversed`).
 *
 * Stateless apart from `BrandUrl`; safe as a plain container resolution
 * under Octane.
 */
final class PayerUrls
{
    public function __construct(private readonly BrandUrl $brandUrl) {}

    /**
     * The order's own page (`commerce.mine.show`).
     */
    public function order(Order $order): string
    {
        return $this->route($order->brand_id, 'commerce.mine.show', ['order' => $order->getKey()]);
    }

    /**
     * The payer's order list (`commerce.mine.index`).
     */
    public function orders(string $brandId): string
    {
        return $this->route($brandId, 'commerce.mine.index');
    }

    /**
     * Any named payer route, absolute on the brand's host — the application
     * URL when the brand has no resolvable host.
     *
     * @param  array<string, string>  $parameters
     */
    public function route(string $brandId, string $routeName, array $parameters = []): string
    {
        $brand = Brand::query()->find($brandId);
        $base = $brand === null ? null : $this->brandUrl->baseFor($brand);

        return $base === null
            ? route($routeName, $parameters, absolute: true)
            : rtrim($base, '/').route($routeName, $parameters, absolute: false);
    }
}
