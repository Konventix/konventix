<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Models\StaticPage;
use Spatie\Permission\PermissionRegistrar;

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

it('refuses the role sync to a token that holds role rights only inside one brand: it runs across every brand and the operator (D-V1-09)', function (): void {
    [$operator] = apiTokenFor(['platform.manage-roles']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brand->getKey());
    PermissionModel::query()->firstOrCreate(['name' => 'platform.manage-roles', 'guard_name' => 'web']);
    $role = Role::query()->create(['name' => 'Brand roles', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $role->givePermissionTo('platform.manage-roles');
    $secret = ApiToken::newSecret();
    ApiToken::factory()->withSecret($secret)->create(['operator_id' => $operator->getKey()])->assignRole($role);
    $registrar->setPermissionsTeamId(null);
    Artisan::shouldReceive('call')->never();

    $response = $this->postJson(apiUrl('brands/sxlan/roles:sync'), [], apiHeaders($secret));

    expect($response->status())->toBeIn([403, 404]);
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

it('answers 500 backfill_failed with the output tail when the command exits non-zero', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.import-data']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Artisan::shouldReceive('call')->once()->with('identity:replay-profiles', [])->andReturn(1);
    Artisan::shouldReceive('output')->andReturn(str_repeat('x', 800).'boom at the end');

    $response = $this->postJson(apiUrl('brands/sxlan/backfills/identity:replay-profiles'), [], apiHeaders($secret))
        ->assertStatus(500)->assertJsonPath('code', 'backfill_failed');
    expect($response->json('detail'))->toEndWith('boom at the end')->and(strlen($response->json('detail')))->toBeLessThan(700);
});

it('answers 500 role_sync_failed when permissions:sync exits non-zero', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.manage-roles']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Artisan::shouldReceive('call')->once()->with('permissions:sync', ['--no-interaction' => true])->andReturn(2);
    Artisan::shouldReceive('output')->andReturn('sync exploded');

    $this->postJson(apiUrl('brands/sxlan/roles:sync'), [], apiHeaders($secret))
        ->assertStatus(500)->assertJsonPath('code', 'role_sync_failed')->assertJsonPath('detail', 'permissions:sync failed (exit 2): sync exploded');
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
