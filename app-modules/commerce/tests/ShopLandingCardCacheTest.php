<?php

declare(strict_types=1);

use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Event\Models\Event;

it('serves the event shop card from the cache for thirty seconds', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();
    $product = Product::factory()->published()->create(['event_id' => $event->getKey(), 'name' => 'Shirt']);
    ProductVariant::factory()->create(['product_id' => $product->getKey()]);
    $card = fn () => collect($this->get('/events/'.$event->slug)->assertOk()->viewData('page')['props']['slots'])
        ->firstWhere('component', 'commerce/ShopLandingCard')['props']['products'];

    expect($card())->toHaveCount(1);
    Product::query()->whereKey($product->getKey())->toBase()->update(['published_at' => null]);
    app()->forgetScopedInstances();
    expect($card())->toHaveCount(1);

    app()->forgetScopedInstances();
    $this->travel(31)->seconds();
    expect($card())->toHaveCount(0);
});
