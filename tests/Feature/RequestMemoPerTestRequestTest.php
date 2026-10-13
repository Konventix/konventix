<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\RequestMemo;

uses(RefreshDatabase::class);

it('starts every test request with a fresh request memo', function (): void {
    $runs = 0;

    Route::get('/_memo-probe', function () use (&$runs) {
        return response((string) app(RequestMemo::class)->remember('probe', function () use (&$runs): int {
            return ++$runs;
        }));
    });

    $this->get('/_memo-probe');
    $this->get('/_memo-probe');

    expect($runs)->toBe(2);
});

it('keeps the brand context the test set up across requests', function (): void {
    $brand = $this->withBrand();

    Route::get('/_memo-probe-2', fn () => response('ok'));

    $this->get('/_memo-probe-2');
    $this->get('/_memo-probe-2');

    expect(app(BrandContext::class)->current()?->getKey())->toBe($brand->getKey());
});
