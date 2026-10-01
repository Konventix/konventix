<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\StaticPage;

it('reads the operator including the small-business flag', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.manage-operator']);
    $operator->forceFill(['small_business_scheme' => true])->save();

    $this->getJson(apiUrl('operator'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.smallBusinessScheme', true)
        ->assertJsonPath('data.apiEnabled', true);
});

it('lists the brands in scope', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.view-brands']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    $this->getJson(apiUrl('brands'), apiHeaders($secret))
        ->assertOk()->assertJsonFragment(['slug' => 'sxlan']);
    $this->getJson(apiUrl('brands/sxlan'), apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.slug', 'sxlan');
});

it('syncs the default roles of a brand', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.manage-roles']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    $this->postJson(apiUrl('brands/sxlan/roles:sync'), [], apiHeaders($secret))
        ->assertOk()
        ->assertJsonFragment(['defaultKey' => 'platform.brand-admin']);
});

it('runs an allowlisted backfill and refuses anything else', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.import-data']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Artisan::shouldReceive('call')->once()->with('event:replay-details', ['--with-state' => true])->andReturn(0);
    Artisan::shouldReceive('output')->andReturn('Replayed 6 event(s).');

    $this->postJson(apiUrl('brands/sxlan/backfills/event:replay-details'), ['withState' => true], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.output', 'Replayed 6 event(s).');
    $this->postJson(apiUrl('brands/sxlan/backfills/migrate:fresh'), [], apiHeaders($secret))
        ->assertNotFound();
});

it('replaces a brand footer list and upserts a static page by slug', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.manage-footer-links', 'platform.manage-static-pages']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    $this->putJson(apiUrl('brands/sxlan/footer-links'), [
        'links' => [['label' => 'Imprint', 'kind' => 'url', 'url' => 'https://example.test/imprint']],
    ], apiHeaders($secret))->assertOk();

    expect(FooterLink::query()->where('brand_id', $brand->getKey())->pluck('label')->all())->toBe(['Imprint']);

    $body = ['title' => 'About', 'slug' => 'about', 'published' => true, 'blocks' => []];
    $this->putJson(apiUrl('brands/sxlan/static-pages/about'), $body, apiHeaders($secret))->assertOk()->assertJsonPath('data.slug', 'about');
    $this->putJson(apiUrl('brands/sxlan/static-pages/about'), [...$body, 'title' => 'About us'], apiHeaders($secret))->assertOk();

    expect(StaticPage::withoutBrandScope()->where('brand_id', $brand->getKey())->pluck('title')->all())->toBe(['About us']);
});
