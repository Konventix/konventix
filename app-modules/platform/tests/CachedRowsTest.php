<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandHostResolver;
use Konventix\Platform\Caching\CachedRows;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\RequestBrandLookup;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Platform\Realtime\BrandBroadcasting;

beforeEach(function (): void {
    config(['cache.stores.brand-rows' => ['driver' => 'array', 'serialize' => true], 'cache.brand_store' => 'brand-rows']);
});

it('rehydrates a warm brand and its operator without a query', function (): void {
    $brand = $this->withBrand();
    $brand->forceFill(['theme_tokens' => ['accent' => '#112233']])->save();
    $id = (string) $brand->getKey();

    queryBudgetQueries(fn () => app(CachedRows::class)->brand($id));

    $loaded = null;
    $queries = queryBudgetQueries(function () use ($id, &$loaded): void {
        $loaded = app(CachedRows::class)->brand($id);
    });

    expect($queries)->toBe([])
        ->and($loaded)->toBeInstanceOf(Brand::class)
        ->and($loaded->exists)->toBeTrue()
        ->and($loaded->theme_tokens)->toBe(['accent' => '#112233'])
        ->and($loaded->relationLoaded('operator'))->toBeTrue()
        ->and($loaded->operator?->getKey())->toBe($brand->operator_id);
});

it('keeps the reverb secret out of the cached brand row altogether', function (): void {
    $brand = $this->withBrand();
    $secret = (string) $brand->fresh()->reverb_app_secret;
    $id = (string) $brand->getKey();
    $dump = '';
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$dump): void {
        $dump .= json_encode($event->value)."\n";
    });
    app(CachedRows::class)->brand($id);

    expect($secret)->not->toBe('')
        ->and($dump)->toContain('reverb_app_key')
        ->and($dump)->not->toContain('reverb_app_secret')
        ->and($dump)->not->toContain($secret)
        ->and(array_key_exists('reverb_app_secret', app(CachedRows::class)->brand($id)->getAttributes()))->toBeFalse();
});

it('still gives broadcasting the right secret from a cache-hydrated brand', function (): void {
    $brand = $this->withBrand();
    $id = (string) $brand->getKey();
    app(CachedRows::class)->brand($id);
    app()->forgetScopedInstances();
    $hydrated = app(CachedRows::class)->brand($id);
    config(['broadcasting.connections.reverb.key' => 'other', 'broadcasting.connections.reverb.app_id' => 'other']);

    app(BrandBroadcasting::class)->useBrand($hydrated);

    $signed = Broadcast::connection('reverb')->getPusher()->authorizeChannel('private-x', '1.2');

    expect($signed)->toBe(json_encode(['auth' => $brand->reverb_app_key.':'.hash_hmac('sha256', '1.2:private-x', (string) $brand->fresh()->reverb_app_secret)], JSON_UNESCAPED_SLASHES))
        ->and(config('broadcasting.connections.reverb.key'))->toBe($brand->reverb_app_key)
        ->and(config('broadcasting.connections.reverb.app_id'))->toBe($id);
});

it('does not null the secret when a cache-hydrated brand is saved', function (): void {
    $brand = $this->withBrand();
    $id = (string) $brand->getKey();
    $secret = $brand->fresh()->reverb_app_secret;
    app(CachedRows::class)->brand($id);
    app()->forgetScopedInstances();

    $hydrated = app(CachedRows::class)->brand($id);
    $hydrated->update(['name' => 'Saved from cache']);

    expect($brand->fresh()->reverb_app_secret)->toBe($secret)
        ->and($brand->fresh()->name)->toBe('Saved from cache');
});

it('shows a brand edit and an operator edit on the next request', function (): void {
    $brand = $this->withBrand();
    $id = (string) $brand->getKey();
    app(CachedRows::class)->brand($id);

    $brand->update(['name' => 'Renamed brand']);
    $brand->operator->forceFill(['name' => 'Renamed operator'])->save();

    app()->forgetScopedInstances();
    $loaded = app(CachedRows::class)->brand($id);

    expect($loaded?->name)->toBe('Renamed brand')
        ->and($loaded?->operator?->name)->toBe('Renamed operator');
});

it('answers null for a brand that is gone, and sees one created later', function (): void {
    $brand = $this->withBrand();
    $id = (string) $brand->getKey();
    expect(app(CachedRows::class)->brand($id))->not->toBeNull();

    $brand->delete();
    app()->forgetScopedInstances();
    expect(app(CachedRows::class)->brand($id))->toBeNull();

    $other = Brand::factory()->create();
    expect(app(CachedRows::class)->brand((string) $other->getKey()))->not->toBeNull();
});

it('resolves the admin host operator without an operators query once warm', function (): void {
    $brand = $this->withBrand();
    $operator = Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => 'console.rows.test'])->save();

    queryBudgetQueries(fn () => app(BrandHostResolver::class)->operatorForHost('console.rows.test'));
    $queries = queryBudgetQueries(function () use ($operator): void {
        expect(app(BrandHostResolver::class)->operatorForHost('console.rows.test')?->getKey())->toBe($operator->getKey());
    });

    expect(implode("\n", $queries))->not->toContain('"operators"');
});

it('lets OperatorSettings read the seller of the request brand without loading the operator', function (): void {
    $brand = $this->withBrand();
    $id = (string) $brand->getKey();
    queryBudgetQueries(fn () => app(CachedRows::class)->brand($id));

    $queries = queryBudgetQueries(function () use ($id): void {
        app(BrandContext::class)->set(app(CachedRows::class)->brand($id));
        app(OperatorSettings::class)->sellerForBrand($id);
        app(OperatorSettings::class)->signupsOpen();
    });

    expect(implode("\n", $queries))->not->toContain('"operators"');
});

it('hands RequestBrandLookup the context brand and the cached row for any other', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();

    app()->forgetScopedInstances();
    app(BrandContext::class)->set($brand);
    $lookup = app(RequestBrandLookup::class);

    expect($lookup->find((string) $brand->getKey()))->toBe($brand)
        ->and($lookup->find((string) $other->getKey())?->getKey())->toBe($other->getKey())
        ->and($lookup->find('missing'))->toBeNull();

    app()->forgetScopedInstances();
    app(BrandContext::class)->set($brand);
    $cold = queryBudgetQueries(function () use ($other): void {
        app(RequestBrandLookup::class)->find((string) $other->getKey());
    });
    expect($cold)->toBe([]);

    app()->forgetScopedInstances();
    app(BrandContext::class)->set($brand);
    $warm = queryBudgetQueries(function () use ($other): void {
        app(RequestBrandLookup::class)->find((string) $other->getKey());
    });
    expect($warm)->toBe([]);
});

it('drops the cached operator row on any operator column change', function (): void {
    $brand = $this->withBrand();
    $operator = Operator::query()->findOrFail($brand->operator_id);
    app(CachedRows::class)->operator((string) $operator->getKey());

    $operator->forceFill(['legal_name' => 'New Legal Name e.V.'])->save();
    app()->forgetScopedInstances();

    expect(app(CachedRows::class)->operator((string) $operator->getKey())?->legal_name)->toBe('New Legal Name e.V.');
});
