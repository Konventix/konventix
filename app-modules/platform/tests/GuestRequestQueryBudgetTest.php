<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\StaticPage;
use Laravel\Pennant\Feature;

/**
 * What a guest GET `/` costs once the per-brand data cache is warm (0.24.0,
 * spec §4a/§7): a brand with a logo, a menu, a footer link, a footer column
 * and a theme, so every cached reader has something to read.
 */
function guestBudgetBrand(Brand $brand): void
{
    Storage::fake('media');
    themeBrandOffering($brand, 'Budget catalogue');

    $logo = MediaItem::factory()->create(['brand_id' => $brand->getKey(), 'alt_text' => 'Budget mark']);
    $brand->forceFill(['logo_media_id' => $logo->getKey()])->save();

    $page = StaticPage::factory()->published()->make(['slug' => 'about', 'title' => 'About']);
    $page->brand_id = $brand->getKey();
    $page->save();

    $item = BrandMenuItem::factory()->forPage($page)->make(['position' => 0]);
    $item->brand_id = $brand->getKey();
    $item->save();

    FooterLink::factory()->create(['operator_id' => $brand->operator_id, 'brand_id' => $brand->getKey(), 'label' => 'Imprint', 'url' => '/pages/imprint']);
    FooterColumn::factory()->create(['operator_id' => $brand->operator_id, 'heading' => 'Contact', 'position' => 0]);
}

/**
 * One guest request from a cold container — the boundary FPM and Octane
 * give (tests.md) — answering with the queries it ran.
 *
 * @return list<string>
 */
function guestBudgetRequest(mixed $test): array
{
    app()->forgetScopedInstances();
    // Octane flushes Pennant's in-memory cache on every request
    // (PennantServiceProvider); a test's shared container would not.
    Feature::flushCache();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $test->get('/')->assertOk();
    DB::disableQueryLog();

    return array_map(fn (array $query): string => $query['query'], DB::getQueryLog());
}

beforeEach(function (): void {
    // A store that serializes the way Redis does, through the cache's
    // unserialize allowlist — the suite's array store never serializes, and
    // a model or Data object in a cached value would only break on a hit
    // (.ai/rules/config.md).
    config([
        'cache.stores.brand-budget' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'brand-budget',
    ]);
});

it('serves a warm guest home within its query budget', function (): void {
    $brand = $this->withBrand();
    guestBudgetBrand($brand);

    $cold = guestBudgetRequest($this);
    $warm = guestBudgetRequest($this);

    // Measured 2026-10-12: 12 queries before the per-brand cache, 4 after
    // it, 2 once the operator's preferences and the shop entry's "any
    // published product?" check (ADR-0080) came from the cache too — the
    // brand by primary key before the controller (spec §4a's target) and
    // the home page the controller reads; 1 once the brand row came from the
    // cache too (0.24.2 B8) and only the home page read stays. Lower is fine,
    // higher fails.
    expect(count($warm))->toBeLessThanOrEqual(1, implode("\n", $warm))
        ->and(count($cold))->toBeGreaterThan(count($warm))
        ->and(implode("\n", $warm))->not->toContain('brand_menu_items')
        ->not->toContain('footer_links')
        ->not->toContain('footer_columns')
        ->not->toContain('"themes"')
        ->not->toContain('brand_domains')
        ->not->toContain('"features"')
        ->not->toContain('media_items')
        ->not->toContain('theme_fonts')
        ->not->toContain('brand_storage_settings')
        ->not->toContain('admin_host')
        ->not->toContain('api_host')
        ->not->toContain('"operators"')
        ->not->toContain('from "brands"')
        ->not->toContain('"products"');
});

it('reads each brand-cache version key once per warm request', function (): void {
    $brand = $this->withBrand();
    guestBudgetBrand($brand);
    guestBudgetRequest($this);

    $versionReads = 0;
    $cacheReads = 0;
    Event::listen([CacheHit::class, CacheMissed::class], function (CacheHit|CacheMissed $event) use (&$versionReads, &$cacheReads): void {
        if ($event->storeName !== 'brand-budget') {
            return;
        }

        $cacheReads++;

        if (str_starts_with($event->key, 'brand-cache:v:')) {
            $versionReads++;
        }
    });

    guestBudgetRequest($this);

    // Measured 2026-10-12: a warm guest `/` read the brand store 18 times
    // before the per-request version memo, 9 of them version keys (one per
    // cached read); with it 11, the global and the brand version once each;
    // 13 with the operator's preferences and the shop's nav visibility
    // cached too; 14 with the brand row and the cached operator row (0.24.2
    // B8: two more reads, one fewer for the operator's preferences, which now
    // find the operator relation loaded, and the DB budget above falls by
    // one); 15 with the cached `api-hosts` set (0.24.2 B13: RestrictApiHost's
    // per-worker static memo is gone, so the warm request no longer depends on
    // a wall-clock memo that sometimes cost a third query); 16 with the
    // footer's block composition read (0.24.2 T18: one read replacing
    // per-request block rendering); 17 with the footer's cached support address
    // (0.26.0 #97: one read, no query on a warm request); 18 with the cookie
    // dialog's privacy link (`PrivacyPolicyLink::forBrand`, shared
    // `cookies.privacyUrl`, #11): one brand-cache read per warm brand-host
    // request, no DB query; 19 with Event's LAN Party Publishing switch
    // (#757, `LppsSwitch`: one brand-cache read per brand-host page, for the
    // discovery link in the head, no DB query). Lower is fine, higher fails.
    expect($versionReads)->toBe(2)
        ->and($cacheReads)->toBeLessThanOrEqual(19);
});

it('recomputes after a brand edit and settles again', function (): void {
    $brand = $this->withBrand();
    guestBudgetBrand($brand);

    guestBudgetRequest($this);
    $warm = count(guestBudgetRequest($this));

    $brand->refresh()->update(['name' => 'Renamed']);

    $afterEdit = guestBudgetRequest($this);
    $settled = guestBudgetRequest($this);

    expect(count($afterEdit))->toBeGreaterThan($warm)
        ->and(implode("\n", $afterEdit))->toContain('brand_menu_items')
        ->and(count($settled))->toBe($warm);
});

it('reads an operator language change on the next request', function (): void {
    $brand = $this->withBrand();
    guestBudgetBrand($brand);
    $brand->refresh()->forceFill(['locale' => null])->save();
    $brand->operator->forceFill(['locale' => 'en'])->save();

    guestBudgetRequest($this);
    guestBudgetRequest($this);
    expect(app()->getLocale())->toBe('en');

    $brand->operator->refresh()->forceFill(['locale' => 'de'])->save();

    $afterEdit = guestBudgetRequest($this);

    expect(app()->getLocale())->toBe('de')
        ->and(implode("\n", $afterEdit))->toContain('"operators"');
});
