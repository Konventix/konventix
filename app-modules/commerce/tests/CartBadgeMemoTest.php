<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Cart\CartSummary;
use Konventix\Commerce\Models\ProductVariant;

it('counts the cart lines once per request however often it is asked', function (): void {
    $brand = $this->withBrand();
    $user = shopBudgetCart($brand, 3);

    $request = Request::create('/');
    $request->setUserResolver(fn () => $user);

    $queries = queryBudgetQueries(function () use ($request, $brand): void {
        $this->withBrand($brand);
        $summary = app(CartSummary::class);
        expect($summary->countFor($request))->toBe(3)
            ->and($summary->countFor($request))->toBe(3)
            ->and(app(CartSummary::class)->countFor($request))->toBe(3);
    });

    expect(count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"cart_lines"'))))->toBe(1);
});

it('counts again on the next request', function (): void {
    $brand = $this->withBrand();
    $user = shopBudgetCart($brand, 1);

    $resolver = fn () => $user;
    $first = Request::create('/');
    $first->setUserResolver($resolver);
    expect(app(CartSummary::class)->countFor($first))->toBe(1);

    shopBudgetProducts($brand, 1);
    $variant = ProductVariant::query()->latest('id')->firstOrFail();
    app(AddProductToCart::class)->handle(
        app(OpenCart::class)->handle($brand->getKey(), $user->getKey()),
        $variant,
        1,
    );

    app()->forgetScopedInstances();
    $this->withBrand($brand);
    $second = Request::create('/');
    $second->setUserResolver($resolver);
    expect(app(CartSummary::class)->countFor($second))->toBe(2);
});

it('answers 0 for a guest without a query', function (): void {
    $this->withBrand();
    $queries = queryBudgetQueries(fn () => expect(app(CartSummary::class)->countFor(Request::create('/')))->toBe(0));

    expect($queries)->toBe([]);
});
