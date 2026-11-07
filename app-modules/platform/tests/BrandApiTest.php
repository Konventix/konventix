<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use Laravel\Pennant\Feature;

/**
 * Brands, module switches and brand features through the token API (#741):
 * the console's brand page over the same Query and Actions. Helper names are
 * prefixed `brandApi`.
 */

/**
 * @param  list<string>  $permissions
 * @return array{secret: string, brand: Brand, operator: Operator, token: ApiToken}
 */
function brandApiWorld(array $permissions = ['platform.view-brands', 'platform.manage-brands', 'platform.manage-module-activation']): array
{
    [$operator, $token, $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan', 'name' => 'SXLAN']);
    $brand->domains()->create(['host' => 'sxlan.test', 'is_primary' => true]);

    return ['secret' => $secret, 'brand' => $brand, 'operator' => $operator, 'token' => $token];
}

/** @return list<string> */
function brandApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'platform.brand-%')->orderBy('id')->pluck('action')->all();
}

it('shows a brand with its identity, hosts primary first and its marks', function (): void {
    ['secret' => $secret, 'brand' => $brand] = brandApiWorld();
    $brand->domains()->create(['host' => 'a.sxlan.test', 'is_primary' => false]);

    $this->getJson(apiUrl('brands/sxlan'), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.id', $brand->getKey())
        ->assertJsonPath('data.domains', ['sxlan.test', 'a.sxlan.test'])
        ->assertJsonPath('data.logoMediaId', null)
        ->assertJsonStructure(['data' => ['currency', 'locale', 'faviconMediaId']])
        ->assertJsonMissingPath('data.reverb_app_key');
    expect($this->getJson(apiUrl('brands'), apiHeaders($secret))->assertOk()->json('data.*.slug'))->toContain('sxlan');
});

it('creates a brand with its hosts and audits the token', function (): void {
    ['secret' => $secret, 'operator' => $operator, 'token' => $token] = brandApiWorld();

    $id = $this->postJson(apiUrl('brands'), ['name' => 'Fresh', 'slug' => 'fresh', 'hosts' => ['fresh.example.test', 'www.fresh.example.test']], apiHeaders($secret))
        ->assertCreated()
        ->assertJsonPath('data.slug', 'fresh')
        ->assertJsonPath('data.domains', ['fresh.example.test', 'www.fresh.example.test'])
        ->json('data.id');

    expect(Brand::query()->whereKey($id)->value('operator_id'))->toBe($operator->getKey());

    $entry = DB::table('audit_log_entries')->where('action', 'platform.brand-created')->sole();
    expect($entry->subject_id)->toBe($id)->and($entry->actor_type)->toBe('api_token')->and($entry->actor_id)->toBe((string) $token->getKey());
});

it('refuses a taken slug, a host that answers elsewhere or for the console, and a bad body, and creates nothing', function (): void {
    ['secret' => $secret] = brandApiWorld();
    $headers = apiHeaders($secret);
    $brands = Brand::query()->count();

    $this->postJson(apiUrl('brands'), ['name' => 'Dup', 'slug' => 'sxlan', 'hosts' => ['dup.test']], $headers)->assertStatus(422)->assertJsonValidationErrors('slug');
    $this->postJson(apiUrl('brands'), ['name' => 'Dup', 'slug' => 'dup', 'hosts' => ['sxlan.test']], $headers)->assertStatus(422)->assertJsonValidationErrors('hosts');
    $this->postJson(apiUrl('brands'), ['name' => 'Dup', 'slug' => 'dup', 'hosts' => ['admin.api.test']], $headers)->assertStatus(422)->assertJsonValidationErrors('hosts');
    $this->postJson(apiUrl('brands'), ['name' => 'Dup', 'slug' => 'Bad Slug', 'hosts' => []], $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    expect(Brand::query()->count())->toBe($brands)->and(brandApiAudited())->toBe([]);
});

it('replaces a brand\'s form, refuses another brand\'s file, and audits', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = brandApiWorld();
    $headers = apiHeaders($secret);
    $own = MediaItem::factory()->create(['brand_id' => $brand->getKey()]);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    $foreign = MediaItem::factory()->create(['brand_id' => $other->getKey()]);
    $body = ['name' => 'SXLAN 2', 'slug' => 'sxlan', 'currency' => 'EUR', 'hosts' => ['sxlan.test', 'new.sxlan.test'], 'logoMediaId' => $own->getKey()];

    $this->putJson(apiUrl('brands/sxlan'), $body, $headers)->assertOk()
        ->assertJsonPath('data.name', 'SXLAN 2')
        ->assertJsonPath('data.domains', ['sxlan.test', 'new.sxlan.test'])
        ->assertJsonPath('data.logoMediaId', $own->getKey());

    $this->putJson(apiUrl('brands/sxlan'), [...$body, 'logoMediaId' => $foreign->getKey()], $headers)->assertStatus(422)->assertJsonValidationErrors('logoMediaId');
    $this->putJson(apiUrl('brands/sxlan'), [...$body, 'slug' => 'other'], $headers)->assertStatus(422)->assertJsonValidationErrors('slug');

    expect(brandApiAudited())->toBe(['platform.brand-updated'])
        ->and($brand->fresh()->logo_media_id)->toBe($own->getKey());
});

it('answers 404 for another operator\'s brand and writes nothing', function (): void {
    ['secret' => $secret] = brandApiWorld();
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'foreign']);
    $headers = apiHeaders($secret);

    $this->getJson(apiUrl('brands/foreign'), $headers)->assertNotFound();
    $this->putJson(apiUrl('brands/foreign'), ['name' => 'X', 'slug' => 'x', 'currency' => 'EUR', 'hosts' => ['x.test']], $headers)->assertNotFound();
    $this->putJson(apiUrl('brands/foreign/modules'), ['modules' => ['sponsoring' => true]], $headers)->assertNotFound();
    $this->putJson(apiUrl('brands/foreign/features'), ['features' => ['commerce:waiting-room' => true]], $headers)->assertNotFound();

    expect($foreign->fresh()->name)->not->toBe('X')->and(brandApiAudited())->toBe([]);
});

it('shows the module and feature switches of a brand', function (): void {
    ['secret' => $secret, 'brand' => $brand] = brandApiWorld();
    $this->activateModule('sponsoring', $brand);

    $response = $this->getJson(apiUrl('brands/sxlan/modules'), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.modules.0.module', fn ($name) => is_string($name));

    $modules = collect($response->json('data.modules'))->pluck('active', 'module');
    $features = collect($response->json('data.features'))->pluck('active', 'name');

    expect($modules['sponsoring'])->toBeTrue()
        ->and($features)->toHaveKey('commerce:waiting-room')
        ->and($response->json('data.alwaysOn'))->toContain('platform');
});

it('switches a module off and on, which takes its endpoints away and back, and audits what changed', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = brandApiWorld(['platform.view-brands', 'platform.manage-module-activation', 'sponsoring.manage-sponsors']);
    $this->activateModule('sponsoring', $brand);
    $headers = apiHeaders($secret);

    $this->getJson(apiUrl('brands/sxlan/sponsors'), $headers)->assertOk();

    $this->putJson(apiUrl('brands/sxlan/modules'), ['modules' => ['sponsoring' => false]], $headers)->assertOk()
        ->assertJson(fn ($json) => $json->has('data.modules')->etc());
    expect(Feature::for($brand)->active('module:sponsoring'))->toBeFalse();
    $this->getJson(apiUrl('brands/sxlan/sponsors'), $headers)->assertForbidden();

    $this->putJson(apiUrl('brands/sxlan/modules'), ['modules' => ['sponsoring' => true]], $headers)->assertOk();
    $this->getJson(apiUrl('brands/sxlan/sponsors'), $headers)->assertOk();

    $entries = DB::table('audit_log_entries')->where('action', 'platform.brand-modules-switched')->orderBy('id')->get();
    expect($entries)->toHaveCount(2)
        ->and(json_decode($entries[0]->context, true))->toMatchArray(['on' => '', 'off' => 'sponsoring'])
        ->and(json_decode($entries[1]->context, true))->toMatchArray(['on' => 'sponsoring', 'off' => ''])
        ->and($entries[0]->actor_id)->toBe((string) $token->getKey());
});

it('refuses a name that is no switchable module or always on, and changes nothing', function (): void {
    ['secret' => $secret, 'brand' => $brand] = brandApiWorld();
    $this->activateModule('sponsoring', $brand);
    $headers = apiHeaders($secret);

    $this->putJson(apiUrl('brands/sxlan/modules'), ['modules' => ['sponsoring' => false, 'no-such-module' => true]], $headers)->assertStatus(422)->assertJsonValidationErrors('modules');
    $this->putJson(apiUrl('brands/sxlan/modules'), ['modules' => ['platform' => false]], $headers)->assertStatus(422)->assertJsonValidationErrors('modules');
    $this->putJson(apiUrl('brands/sxlan/modules'), ['modules' => ['sponsoring' => 'maybe']], $headers)->assertStatus(422);
    $this->putJson(apiUrl('brands/sxlan/modules'), [], $headers)->assertStatus(422);
    $this->putJson(apiUrl('brands/sxlan/features'), ['features' => ['made:up' => true]], $headers)->assertStatus(422)->assertJsonValidationErrors('features');

    expect(Feature::for($brand)->active('module:sponsoring'))->toBeTrue()->and(brandApiAudited())->toBe([]);
});

it('switches a brand feature for that brand only and audits it', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = brandApiWorld();
    $sibling = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sibling']);

    $this->putJson(apiUrl('brands/sxlan/features'), ['features' => ['commerce:waiting-room' => true]], apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.features.0.name', 'commerce:waiting-room')
        ->assertJsonPath('data.features.0.active', true);

    expect(Feature::for($brand)->active('commerce:waiting-room'))->toBeTrue()
        ->and(Feature::for($sibling)->active('commerce:waiting-room'))->toBeFalse()
        ->and(brandApiAudited())->toBe(['platform.brand-features-switched']);
});

it('refuses each brand write to a token without that capability', function (): void {
    // Everything a brand-level role may hold, but none of the operator-only brand capabilities.
    ['secret' => $secret, 'brand' => $brand] = brandApiWorld(['platform.view-brands', 'platform.manage-brand-theme', 'platform.manage-static-pages']);
    $this->activateModule('sponsoring', $brand);
    $headers = apiHeaders($secret);

    $this->postJson(apiUrl('brands'), ['name' => 'X', 'slug' => 'x', 'hosts' => ['x.test']], $headers)->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan'), ['name' => 'X', 'slug' => 'sxlan', 'currency' => 'EUR', 'hosts' => ['x.test']], $headers)->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan/modules'), ['modules' => ['sponsoring' => false]], $headers)->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan/features'), ['features' => ['commerce:waiting-room' => true]], $headers)->assertForbidden();

    expect(Feature::for($brand)->active('module:sponsoring'))->toBeTrue()->and(brandApiAudited())->toBe([]);
});

it('refuses the activation read to a token without view-brands', function (): void {
    ['secret' => $secret] = brandApiWorld(['platform.manage-brands']);

    $this->getJson(apiUrl('brands/sxlan/modules'), apiHeaders($secret))->assertForbidden();
});

it('offers a dry run on a brand\'s form and features, and none on creating a brand or switching modules', function (): void {
    ['secret' => $secret, 'brand' => $brand] = brandApiWorld();
    $headers = apiHeaders($secret);

    $this->putJson(apiUrl('brands/sxlan?dryRun=true'), ['name' => 'Renamed', 'slug' => 'sxlan', 'currency' => 'EUR', 'hosts' => ['sxlan.test', 'extra.sxlan.test']], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.name', 'Renamed');
    $this->putJson(apiUrl('brands/sxlan?dryRun=true'), ['name' => 'Renamed', 'slug' => 'taken', 'currency' => 'EUR', 'hosts' => ['sxlan.test']], $headers)->assertOk();
    $this->putJson(apiUrl('brands/sxlan/features?dryRun=true'), ['features' => ['commerce:waiting-room' => true]], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.features.0.active', true);

    // Pennant keeps resolved values in memory for the length of a request (Octane flushes it per request).
    Feature::flushCache();

    expect($brand->fresh()->name)->toBe('SXLAN')
        ->and($brand->domains()->pluck('host')->all())->toBe(['sxlan.test'])
        ->and(Feature::for($brand)->active('commerce:waiting-room'))->toBeFalse()
        ->and(brandApiAudited())->toBe([]);

    foreach ([['post', 'brands', ['name' => 'Fresh', 'slug' => 'fresh', 'hosts' => ['fresh.example.test']]], ['put', 'brands/sxlan/modules', ['modules' => ['sponsoring' => false]]]] as [$method, $path, $body]) {
        $this->json($method, apiUrl($path.'?dryRun=true'), $body, $headers)->assertStatus(400)->assertJsonPath('code', 'dry_run_unsupported');
    }

    // A refused body is refused the same way.
    $this->putJson(apiUrl('brands/sxlan?dryRun=true'), ['name' => 'Renamed', 'slug' => 'sxlan', 'currency' => 'EUR', 'hosts' => ['sxlan.test'], 'logoMediaId' => MediaItem::factory()->create(['brand_id' => Brand::factory()->create(['operator_id' => $brand->operator_id])->getKey()])->getKey()], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('logoMediaId');
});
