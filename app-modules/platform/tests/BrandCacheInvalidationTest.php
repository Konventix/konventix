<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\UpdateBrand;
use Konventix\Platform\Actions\UpdateBrandMenu;
use Konventix\Platform\Actions\UpdateFooterColumns;
use Konventix\Platform\Actions\UpdateFooterLinks;
use Konventix\Platform\Branding\BrandIdentityResolver;
use Konventix\Platform\Brands\BrandHostResolver;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Data\BrandMenuData;
use Konventix\Platform\Data\FooterColumnsData;
use Konventix\Platform\Data\FooterLinksData;
use Konventix\Platform\Data\UpdateBrandData;
use Konventix\Platform\Enums\PageVisibility;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Navigation\BrandMenu;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Laravel\Pennant\Feature;

/**
 * Review focus 3 (plan 0.24.0): an edit to anything `BrandCache` holds
 * shows on the very next request, because the write bumps the brand's
 * version after commit — and the per-viewer part never lands in the cache.
 */

/**
 * One request from a cold container (the FPM/Octane boundary, tests.md),
 * answering with its Inertia props.
 *
 * @return array<string, mixed>
 */
function brandCacheProps(mixed $test, string $url = '/'): array
{
    app()->forgetScopedInstances();
    Feature::flushCache();
    $props = [];
    $test->get($url)->assertInertia(function (AssertableInertia $page) use (&$props): void {
        $props = $page->toArray()['props'];
    });

    return $props;
}

/**
 * @return list<string>
 */
function brandCacheMenuLabels(mixed $test): array
{
    return array_column(brandCacheProps($test)['brandMenu'], 'label');
}

function brandCacheMenuPage(Brand $brand, string $slug, PageVisibility $visibility = PageVisibility::Public): StaticPage
{
    $page = StaticPage::factory()->published()->make(['slug' => $slug, 'title' => ucfirst($slug), 'visibility' => $visibility]);
    $page->brand_id = $brand->getKey();
    $page->save();

    $item = BrandMenuItem::factory()->forPage($page)->make(['position' => 0]);
    $item->brand_id = $brand->getKey();
    $item->save();

    return $page;
}

it('shows a menu emptied by the editor on the next request', function (): void {
    $brand = $this->withBrand();
    brandCacheMenuPage($brand, 'about');
    expect(brandCacheMenuLabels($this))->toBe(['About']);

    // A query-builder delete and no new rows: no model event fires.
    app(UpdateBrandMenu::class)->handle(Operator::query()->findOrFail($brand->operator_id), new BrandMenuData(brandId: $brand->getKey(), items: []));

    expect(brandCacheMenuLabels($this))->toBe([]);
});

it('drops an unpublished page from the cached menu', function (): void {
    $brand = $this->withBrand();
    $page = brandCacheMenuPage($brand, 'about');
    expect(brandCacheMenuLabels($this))->toBe(['About']);

    $page->forceFill(['published_at' => null])->save();

    expect(brandCacheMenuLabels($this))->toBe([]);
});

it('filters the cached menu per viewer, outside the cache', function (): void {
    $brand = $this->withBrand();
    brandCacheMenuPage($brand, 'members', PageVisibility::Members);

    expect(brandCacheMenuLabels($this))->toBe([]);

    $this->actingAs(User::factory()->create());
    expect(brandCacheMenuLabels($this))->toBe(['Members']);
});

it('shows footer edits on the next request, emptied lists included', function (): void {
    $brand = $this->withBrand();
    $operator = Operator::query()->findOrFail($brand->operator_id);
    FooterLink::factory()->create(['operator_id' => $operator->getKey(), 'label' => 'Imprint']);
    FooterColumn::factory()->create(['operator_id' => $operator->getKey(), 'heading' => 'Contact']);

    $footer = brandCacheProps($this)['footer'];
    expect(array_column($footer['links'], 'label'))->toBe(['Imprint'])
        ->and(array_column($footer['columns'], 'heading'))->toBe(['Contact']);

    // Operator-wide rows: every brand of the operator is bumped.
    FooterLink::query()->firstOrFail()->update(['label' => 'Legal']);
    expect(array_column(brandCacheProps($this)['footer']['links'], 'label'))->toBe(['Legal']);

    app(UpdateFooterLinks::class)->handle($operator, new FooterLinksData(brandId: null, links: []));
    app(UpdateFooterColumns::class)->handle($operator, new FooterColumnsData(brandId: null, columns: []));

    $footer = brandCacheProps($this)['footer'];
    expect($footer['links'])->toBe([])
        ->and($footer['columns'])->toBe([]);
});

it('shows a renamed brand and a re-labelled logo on the next request', function (): void {
    Storage::fake('media');
    $brand = $this->withBrand();
    $logo = MediaItem::factory()->create(['brand_id' => $brand->getKey(), 'alt_text' => 'Old mark']);
    $brand->forceFill(['logo_media_id' => $logo->getKey()])->save();

    $props = brandCacheProps($this);
    expect($props['name'])->toBe($brand->name)
        ->and($props['brand']['logoAlt'])->toBe('Old mark');

    $brand->update(['name' => 'Renamed']);
    expect(brandCacheProps($this)['name'])->toBe('Renamed');

    $logo->update(['alt_text' => 'New mark']);
    expect(brandCacheProps($this)['brand']['logoAlt'])->toBe('New mark');
});

it('shows a brand edit to a render later in the same request', function (): void {
    $brand = $this->withBrand();
    $resolver = app(BrandIdentityResolver::class);

    expect($resolver->forBrand($brand)->name)->toBe($brand->name);

    // No request boundary: the console saves and then renders the shell.
    $brand->update(['name' => 'Renamed mid-request']);

    expect(app(BrandIdentityResolver::class))->toBe($resolver)
        ->and($resolver->forBrand($brand->refresh())->name)->toBe('Renamed mid-request');
});

it('follows domain and admin-host changes in the host lookup', function (): void {
    $brand = $this->withBrand();
    $hosts = app(BrandHostResolver::class);

    expect($hosts->brandForHost('later.test'))->toBeNull();

    $brand->domains()->create(['host' => 'later.test', 'is_primary' => false]);
    expect($hosts->brandForHost('later.test')?->getKey())->toBe($brand->getKey());

    $brand->domains()->where('host', 'later.test')->firstOrFail()->delete();
    expect($hosts->brandForHost('later.test'))->toBeNull();

    $operator = Operator::query()->findOrFail($brand->operator_id);
    $old = $operator->admin_host;
    expect($hosts->operatorForHost('console.later.test'))->toBeNull();

    $operator->forceFill(['admin_host' => 'console.later.test'])->save();
    expect($hosts->operatorForHost('console.later.test')?->getKey())->toBe($operator->getKey());

    if ($old !== null) {
        expect($hosts->operatorForHost($old))->toBeNull();
    }
});

it('shows a feature toggled for the brand in the navigation on the next request', function (): void {
    $brand = $this->withBrand();
    app(NavigationRegistry::class)->add(new NavigationItem(module: 'platform', label: 'Feature probe', url: '/feature-probe', feature: 'platform:cache-probe'));
    Feature::define('platform:cache-probe', false);

    $labels = fn (): array => array_column(brandCacheProps($this)['nav'], 'label');
    expect($labels())->not->toContain('Feature probe');

    Feature::for($brand)->activate('platform:cache-probe');
    expect($labels())->toContain('Feature probe');

    Feature::for($brand)->deactivate('platform:cache-probe');
    expect($labels())->not->toContain('Feature probe');
});

it('does not bump when a write rolls back', function (): void {
    $brand = $this->withBrand();
    $version = app(BrandCache::class)->version($brand->getKey());

    try {
        DB::transaction(function () use ($brand): void {
            $brand->update(['name' => 'Never']);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(app(BrandCache::class)->version($brand->getKey()))->toBe($version);
});

it('drops a deleted logo from the cached identity on the next request', function (): void {
    Storage::fake('media');
    $brand = $this->withBrand();
    $logo = MediaItem::factory()->create(['brand_id' => $brand->getKey(), 'alt_text' => 'Doomed mark']);
    $brand->forceFill(['logo_media_id' => $logo->getKey()])->save();

    expect(brandCacheProps($this)['brand']['logoAlt'])->toBe('Doomed mark');

    // The logo FKs null on delete, so by `deleted` the brand no longer
    // names the item: the wearers are captured while `deleting`.
    $logo->delete();

    expect($brand->refresh()->logo_media_id)->toBeNull()
        ->and(brandCacheProps($this)['brand']['logoAlt'])->not->toBe('Doomed mark');
});

it('stops resolving a host removed through UpdateBrand', function (): void {
    $brand = $this->withBrand();
    $brand->domains()->create(['host' => 'leaving.test', 'is_primary' => false]);
    $hosts = app(BrandHostResolver::class);
    expect($hosts->brandForHost('leaving.test')?->getKey())->toBe($brand->getKey());

    $kept = $brand->domains()->where('host', '!=', 'leaving.test')->pluck('host')->all();
    app(UpdateBrand::class)->handle($brand, new UpdateBrandData(
        name: $brand->name,
        slug: $brand->slug,
        currency: $brand->currency,
        hosts: $kept,
    ));

    app()->forgetScopedInstances();
    expect(app(BrandHostResolver::class)->brandForHost('leaving.test'))->toBeNull();
});

it('shows a catalogue theme edit and a new default theme on the next request', function (): void {
    Storage::fake('media');
    $brand = $this->withBrand();
    [$own, [$catalogue]] = themeBrandOffering($brand, 'Before');

    $selection = brandCacheProps($this)['themeSelection'];
    expect(array_column($selection['options'], 'name'))->toContain('Before')
        ->and($selection['defaultThemeId'])->toBe((string) $own->getKey());

    $catalogue->update(['name' => 'After']);
    expect(array_column(brandCacheProps($this)['themeSelection']['options'], 'name'))->toContain('After')->not->toContain('Before');

    $brand->refresh()->forceFill(['default_theme_id' => $catalogue->getKey()])->save();
    expect(brandCacheProps($this)['themeSelection']['defaultThemeId'])->toBe((string) $catalogue->getKey());
});

it('reads the menu of the brand it is asked for, not the ambient one', function (): void {
    $brand = $this->withBrand();
    brandCacheMenuPage($brand, 'mine');

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id]);
    brandCacheMenuPage($other, 'theirs');

    // The ambient brand stays `$brand`; ask for the other one.
    $labels = array_map(
        fn ($entry): string => $entry->label,
        app(BrandMenu::class)->forViewer($other, null),
    );

    expect($labels)->toBe(['Theirs']);
});

it('keeps an unknown host for seconds, not minutes', function (): void {
    $brand = $this->withBrand();
    $hosts = app(BrandHostResolver::class);
    expect($hosts->brandForHost('scanned.test'))->toBeNull();

    // A write no observer sees, so only the miss's own TTL can end it.
    DB::table('brand_domains')->insert([
        'id' => (string) Str::ulid(),
        'brand_id' => $brand->getKey(),
        'host' => 'scanned.test',
        'is_primary' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect($hosts->brandForHost('scanned.test'))->toBeNull();

    $this->travel(31)->seconds();
    expect($hosts->brandForHost('scanned.test')?->getKey())->toBe($brand->getKey());

    // A hit lives for the full TTL.
    DB::table('brand_domains')->where('host', 'scanned.test')->delete();
    $this->travel(5)->minutes();
    expect($hosts->brandForHost('scanned.test')?->getKey())->toBe($brand->getKey());
});
