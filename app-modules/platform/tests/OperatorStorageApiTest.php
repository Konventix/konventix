<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Storage\InternalEndpointGuard;

// No test here may depend on real DNS: a name that does not resolve is refused.
beforeEach(function (): void {
    app()->instance(InternalEndpointGuard::class, new InternalEndpointGuard(fn (string $host): array => ['203.0.113.7']));
});

/**
 * The operator's settings, a brand's storage settings and media deletion
 * through the token API (#741): the console's Queries and Actions, so rights,
 * validation and the "files still live there" refusal are the console's.
 * Helper names are prefixed `opApi`.
 */

/**
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, operator: Operator, token: ApiToken}
 */
function opApiWorld(?array $permissions = null): array
{
    [$operator, $token, $secret] = apiTokenFor($permissions ?? ['platform.manage-operator', 'platform.manage-storage-settings', 'platform.view-media', 'platform.manage-media']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    return ['secret' => $secret, 'brand' => $brand, 'operator' => $operator, 'token' => $token];
}

/** @return array<string, mixed> */
function opApiOperatorBody(array $overrides = []): array
{
    return ['name' => 'SXLAN Events', 'legalName' => 'SXLAN e.V.', 'contactEmail' => 'office@sxlan.test', 'addressLine' => 'Main St 1', 'postalCode' => '12345', 'city' => 'Town', 'countryCode' => 'DE', 'vatId' => 'DE123', 'taxNumber' => null, 'smallBusinessScheme' => false, 'signupsOpen' => true, 'dateFormat' => 'DD.MM.YYYY', 'timeFormat' => '24h', 'locale' => 'en', ...$overrides];
}

/** @return array<string, mixed> */
function opApiStorageBody(array $overrides = []): array
{
    return ['useOwnStorage' => true, 'bucket' => 'sxlan-media', 'region' => 'eu-1', 'endpoint' => 'https://s3.example.test', 'prefix' => 'media', 'usePathStyleEndpoint' => true, 'publicDirect' => false, 'url' => null, 'accessKeyId' => 'AKIAEXAMPLE', 'secretAccessKey' => 'super-secret-value-123', ...$overrides];
}

it('shows and replaces the operator\'s settings, audits the changed fields by name, and leaves the API and MCP switches out', function (): void {
    ['secret' => $secret, 'operator' => $operator, 'token' => $token] = opApiWorld();
    $operator->forceFill(['mcp_enabled' => false])->save();
    $headers = apiHeaders($secret);

    $this->getJson(apiUrl('operator/settings'), $headers)->assertOk()
        ->assertJsonStructure(['data' => ['name', 'legalName', 'vatId', 'smallBusinessScheme', 'dateFormat', 'locale']])
        ->assertJsonMissingPath('data.apiEnabled')
        ->assertJsonMissingPath('data.mcpEnabled');

    $this->putJson(apiUrl('operator/settings'), opApiOperatorBody(['legalName' => 'SXLAN Verein e.V.', 'smallBusinessScheme' => true]), $headers)->assertOk()
        ->assertJsonPath('data.legalName', 'SXLAN Verein e.V.')
        ->assertJsonPath('data.smallBusinessScheme', true)
        ->assertJsonMissingPath('data.apiEnabled');

    $entry = DB::table('audit_log_entries')->where('action', 'platform.operator-settings-saved')->sole();
    expect($entry->actor_type)->toBe('api_token')->and($entry->actor_id)->toBe((string) $token->getKey())
        ->and($entry->context)->toContain('legal_name')->not->toContain('Verein');
});

it('does not change the API or MCP switch when a body sends them, and raises no switch event', function (): void {
    ['secret' => $secret, 'operator' => $operator] = opApiWorld();
    $operator->forceFill(['api_enabled' => true, 'mcp_enabled' => false])->save();

    $this->putJson(apiUrl('operator/settings'), opApiOperatorBody(['apiEnabled' => false, 'mcpEnabled' => true]), apiHeaders($secret))->assertOk();

    $operator->refresh();
    expect($operator->api_enabled)->toBeTrue()->and($operator->mcp_enabled)->toBeFalse()
        ->and(DB::table('audit_log_entries')->where('action', 'like', '%api-switched%')->orWhere('action', 'like', '%mcp-switched%')->count())->toBe(0);
    // The API still answers the next call.
    $this->getJson(apiUrl('operator/settings'), apiHeaders($secret))->assertOk();
});

it('validates the operator settings', function (): void {
    ['secret' => $secret] = opApiWorld();
    $this->putJson(apiUrl('operator/settings'), opApiOperatorBody(['legalName' => '', 'countryCode' => 'Germany']), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['legalName', 'countryCode']);

});

it('refuses the operator settings to a brand-level token', function (): void {
    ['secret' => $secret] = opApiWorld(['platform.view-brands', 'platform.manage-brand-menu']);

    $this->getJson(apiUrl('operator/settings'), apiHeaders($secret))->assertForbidden();
    $this->putJson(apiUrl('operator/settings'), opApiOperatorBody(), apiHeaders($secret))->assertForbidden();
    expect(DB::table('audit_log_entries')->where('action', 'platform.operator-settings-saved')->count())->toBe(0);
});

it('sets a brand\'s storage, never returns the secret, and keeps it when a later save sends none', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = opApiWorld();
    $headers = apiHeaders($secret);

    $body = $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(), $headers)->assertOk()
        ->assertJsonPath('data.bucket', 'sxlan-media')
        ->assertJsonPath('data.hasSecretAccessKey', true)
        ->assertJsonPath('data.accessKeyId', 'AKIAEXAMPLE')
        ->assertJsonMissingPath('data.secretAccessKey')
        ->getContent();
    expect($body)->not->toContain('super-secret-value-123');

    expect($this->getJson(apiUrl('brands/sxlan/storage-settings'), $headers)->assertOk()->assertJsonPath('data.hasSecretAccessKey', true)->getContent())->not->toContain('super-secret');

    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(['bucket' => 'renamed', 'secretAccessKey' => null]), $headers)->assertOk()->assertJsonPath('data.bucket', 'renamed');
    expect(BrandStorageSetting::withoutBrandScope()->where('brand_id', $brand->getKey())->sole()->credentials['secret'])->toBe('super-secret-value-123');

    $entries = DB::table('audit_log_entries')->where('action', 'platform.storage-settings-saved')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries->pluck('context')->implode(' '))->not->toContain('super-secret')->toContain('s3.example.test')->toContain('"secret_changed":true')
        ->and($entries[0]->actor_id)->toBe((string) $token->getKey());
});

it('keeps the secret out of an error, an endpoint that carries credentials is refused, and a first save needs a secret', function (): void {
    ['secret' => $secret] = opApiWorld();
    $headers = apiHeaders($secret);

    $response = $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(['endpoint' => 'https://key:super-secret-value-123@s3.example.test']), $headers)
        ->assertStatus(422)->assertJsonValidationErrors('endpoint');
    expect($response->getContent())->not->toContain('super-secret-value-123');

    $response = $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(['bucket' => null]), $headers)->assertStatus(422)->assertJsonValidationErrors('bucket');
    expect($response->getContent())->not->toContain('super-secret-value-123');

    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(['secretAccessKey' => null]), $headers)->assertStatus(422)->assertJsonValidationErrors('secretAccessKey');
    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(['endpoint' => 'not a url']), $headers)->assertStatus(422)->assertJsonValidationErrors('endpoint');

    expect(BrandStorageSetting::withoutBrandScope()->count())->toBe(0);
});

it('contacts nothing and changes nothing on a dry run of a storage save', function (): void {
    ['secret' => $secret] = opApiWorld();
    Http::fake();

    $response = $this->putJson(apiUrl('brands/sxlan/storage-settings?dryRun=true'), opApiStorageBody(), apiHeaders($secret))
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.bucket', 'sxlan-media');

    expect($response->getContent())->not->toContain('super-secret-value-123');
    Http::assertNothingSent();
    expect(BrandStorageSetting::withoutBrandScope()->count())->toBe(0)
        ->and(DB::table('audit_log_entries')->where('action', 'platform.storage-settings-saved')->count())->toBe(0);
});

it('refuses clearing storage while files still live in the brand\'s bucket', function (): void {
    ['secret' => $secret, 'brand' => $brand] = opApiWorld();
    $headers = apiHeaders($secret);
    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(), $headers)->assertOk();
    MediaItem::factory()->create(['brand_id' => $brand->getKey(), 'disk' => 'media:'.$brand->getKey()]);

    $this->putJson(apiUrl('brands/sxlan/storage-settings'), ['useOwnStorage' => false], $headers)->assertStatus(422)->assertJsonValidationErrors('useOwnStorage');

    expect(BrandStorageSetting::withoutBrandScope()->count())->toBe(1);
});

it('refuses storage settings to a token without the operator-only capability and to another operator\'s brand', function (): void {
    ['secret' => $secret] = opApiWorld(['platform.view-brands', 'platform.manage-media']);
    Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'foreign']);

    $this->getJson(apiUrl('brands/sxlan/storage-settings'), apiHeaders($secret))->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(), apiHeaders($secret))->assertForbidden();

});

it('answers 404 for another operator\'s brand storage', function (): void {
    ['secret' => $secret] = opApiWorld();
    Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'foreign']);

    $this->getJson(apiUrl('brands/foreign/storage-settings'), apiHeaders($secret))->assertNotFound();
    $this->putJson(apiUrl('brands/foreign/storage-settings'), opApiStorageBody(), apiHeaders($secret))->assertNotFound();
    expect(BrandStorageSetting::withoutBrandScope()->count())->toBe(0);
});

it('deletes an unused media file and refuses one that is still used, audited', function (): void {
    ['secret' => $secret, 'brand' => $brand] = opApiWorld();
    $headers = apiHeaders($secret);
    $free = MediaItem::factory()->create(['brand_id' => $brand->getKey()]);
    $used = MediaItem::factory()->create(['brand_id' => $brand->getKey()]);
    DB::table('media_usages')->insert(['id' => (string) Str::ulid(), 'media_item_id' => $used->getKey(), 'brand_id' => $brand->getKey(), 'module' => 'platform', 'entity_type' => 'brand', 'entity_id' => (string) Str::ulid(), 'created_at' => now(), 'updated_at' => now()]);

    $this->deleteJson(apiUrl("brands/sxlan/media/{$free->getKey()}"), [], $headers)->assertNoContent();
    $this->deleteJson(apiUrl("brands/sxlan/media/{$used->getKey()}"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('media');
    $this->deleteJson(apiUrl("brands/sxlan/media/{$free->getKey()}"), [], $headers)->assertNotFound();

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    $foreign = MediaItem::factory()->create(['brand_id' => $other->getKey()]);
    $this->deleteJson(apiUrl("brands/sxlan/media/{$foreign->getKey()}"), [], $headers)->assertNotFound();

    expect(MediaItem::withoutBrandScope()->whereKey($used->getKey())->exists())->toBeTrue()
        ->and(DB::table('audit_log_entries')->where('action', 'platform.media-deleted')->count())->toBe(1);
});

it('runs a dry run of the operator settings and of a media delete without changing anything', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = opApiWorld();
    $headers = apiHeaders($secret);
    $item = MediaItem::factory()->create(['brand_id' => $brand->getKey()]);
    $before = $operator->fresh()->legal_name;

    $this->putJson(apiUrl('operator/settings?dryRun=true'), opApiOperatorBody(['legalName' => 'Somebody Else GmbH']), $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.legalName', 'Somebody Else GmbH');
    $this->deleteJson(apiUrl("brands/sxlan/media/{$item->getKey()}?dryRun=true"), [], $headers)->assertNoContent()->assertHeader('Konventix-Dry-Run', 'true');

    expect($operator->fresh()->legal_name)->toBe($before)
        ->and(MediaItem::withoutBrandScope()->whereKey($item->getKey())->exists())->toBeTrue()
        ->and(DB::table('audit_log_entries')->whereIn('action', ['platform.operator-settings-saved', 'platform.media-deleted'])->count())->toBe(0);
});

it('refuses a storage endpoint on the instance\'s own network on the token route, and writes nothing (S1)', function (string $endpoint): void {
    ['secret' => $secret, 'brand' => $brand] = opApiWorld();

    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(['endpoint' => $endpoint]), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors('endpoint');

    expect(BrandStorageSetting::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(0);
})->with(['http://169.254.169.254', 'http://localhost:6379', 'http://10.0.0.5:9000', 'http://[::1]:8080', 'http://valkey', 'http://127.1']);

it('lets a token use an internal endpoint host the instance lists (S1)', function (): void {
    config(['platform.storage.allowed_endpoint_hosts' => ['garage']]);
    ['secret' => $secret] = opApiWorld();

    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(['endpoint' => 'http://garage:3900']), apiHeaders($secret))->assertOk();
});

it('refuses repointing a brand\'s own storage while files live in it, but lets the key change (S2)', function (): void {
    ['secret' => $secret, 'brand' => $brand] = opApiWorld();
    $headers = apiHeaders($secret);
    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(), $headers)->assertOk();
    MediaItem::factory()->create(['brand_id' => $brand->getKey(), 'disk' => 'media:'.$brand->getKey()]);

    foreach (['bucket' => 'attacker', 'endpoint' => 'https://evil.example.test', 'url' => 'https://cdn.example.test'] as $field => $value) {
        foreach (['', '?dryRun=true'] as $query) {
            $this->putJson(apiUrl("brands/sxlan/storage-settings{$query}"), opApiStorageBody([$field => $value, 'secretAccessKey' => null]), $headers)
                ->assertStatus(422)->assertJsonValidationErrors($field);
        }
    }

    expect(BrandStorageSetting::withoutBrandScope()->where('brand_id', $brand->getKey())->sole())->bucket->toBe('sxlan-media');

    // Only the key and secret: allowed; and the same body again changes nothing.
    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(['accessKeyId' => 'AKIANEW', 'secretAccessKey' => 'rotated-secret-456']), $headers)->assertOk();
    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(['secretAccessKey' => null]), $headers)->assertOk();
});

it('repoints storage freely while no file lives in it (S2)', function (): void {
    ['secret' => $secret] = opApiWorld();
    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(), apiHeaders($secret))->assertOk();

    $this->putJson(apiUrl('brands/sxlan/storage-settings'), opApiStorageBody(['bucket' => 'other', 'secretAccessKey' => null]), apiHeaders($secret))->assertOk()->assertJsonPath('data.bucket', 'other');
});
