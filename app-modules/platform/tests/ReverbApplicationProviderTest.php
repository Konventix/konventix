<?php

declare(strict_types=1);

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Realtime\BrandApplicationProvider;
use Konventix\Platform\Realtime\OperatorReverbApp;
use Laravel\Reverb\Exceptions\InvalidApplication;

/**
 * ADR-0025: one shared Reverb server, one application per brand. The provider
 * turns brand rows into Reverb applications, so brand isolation rests on the
 * credentials and origins asserted here.
 */
it('provisions reverb credentials when a brand is created', function (): void {
    // Built through the relation because `brands.operator_id` is NOT NULL
    // since slice 15b — a brand belongs to an operator by construction.
    $brand = Operator::factory()->create()->brands()->create(['name' => 'SXLan', 'slug' => 'sxlan']);

    expect($brand->reverb_app_key)->toBeString()->not->toBe('')
        ->and($brand->reverb_app_secret)->toBeString()->not->toBe('');
});

it('gives every brand its own credentials', function (): void {
    $first = Brand::factory()->create();
    $second = Brand::factory()->create();

    expect($first->reverb_app_key)->not->toBe($second->reverb_app_key)
        ->and($first->reverb_app_secret)->not->toBe($second->reverb_app_secret);
});

it('exposes a brand as a reverb application under its own credentials', function (): void {
    $brand = Brand::factory()->withDomain('sxlan.test')->create();

    $application = new BrandApplicationProvider()->findByKey((string) $brand->reverb_app_key);

    expect($application->id())->toBe($brand->getKey())
        ->and($application->key())->toBe($brand->reverb_app_key)
        ->and($application->secret())->toBe($brand->reverb_app_secret);
});

it('finds a brand application by its ulid', function (): void {
    $brand = Brand::factory()->create();

    expect(new BrandApplicationProvider()->findById($brand->getKey())->key())
        ->toBe($brand->reverb_app_key);
});

it('pins allowed origins to exactly the hosts the brand answers on', function (): void {
    $brand = Brand::factory()->create();
    $brand->domains()->create(['host' => 'sxlan.test', 'is_primary' => true]);
    $brand->domains()->create(['host' => 'www.sxlan.test', 'is_primary' => false]);

    Brand::factory()->withDomain('other.test')->create();

    $application = new BrandApplicationProvider()->findById($brand->getKey());

    expect($application->allowedOrigins())
        ->toBe(['sxlan.test', 'www.sxlan.test'])
        ->not->toContain('*');
});

it('gives a brand without domains an unmatchable origin list, never a wildcard', function (): void {
    $brand = Brand::factory()->create();

    expect(new BrandApplicationProvider()->findById($brand->getKey())->allowedOrigins())
        ->toBe([]);
});

it('rejects unknown applications', function (): void {
    Brand::factory()->create();

    new BrandApplicationProvider()->findByKey('no-such-key');
})->throws(InvalidApplication::class);

it('lists one application per brand, and the operator console\'s', function (): void {
    Brand::factory()->count(2)->create();

    $applications = new BrandApplicationProvider()->all();
    $operatorApp = OperatorReverbApp::fromConfig(config());

    // The localhost brand from TestCase::setUp() plus two more = 3 brand
    // apps, plus the one operator app (#374) = 4.
    expect($applications)->toHaveCount(4)
        ->and($applications->map->id()->all())
        ->toEqualCanonicalizing([...Brand::query()->pluck('id')->all(), $operatorApp?->id]);
});

it('answers for the operator console app by id and by key, pinned to the admin hosts only', function (): void {
    Operator::query()->firstOrFail()->forceFill(['admin_host' => 'admin.sxlan.test'])->save();
    Operator::factory()->create(['admin_host' => 'admin.second.test']);
    Brand::factory()->withDomain('sxlan.test')->create();
    $operatorApp = OperatorReverbApp::fromConfig(config());

    $byKey = new BrandApplicationProvider()->findByKey((string) $operatorApp?->key);
    $byId = new BrandApplicationProvider()->findById((string) $operatorApp?->id);

    // Every operator's console host, ordered by host; no brand host, no wildcard.
    expect($byKey->id())->toBe($operatorApp?->id)
        ->and($byKey->secret())->toBe($operatorApp?->secret)
        ->and($byId->key())->toBe($operatorApp?->key)
        ->and($byKey->allowedOrigins())->toBe(['admin.second.test', 'admin.sxlan.test'])
        ->and($byKey->allowedOrigins())->not->toContain('sxlan.test')
        ->and($byKey->allowedOrigins())->not->toContain('*');
});

it('keeps answering brand apps by their own credentials beside the operator app', function (): void {
    $brand = Brand::factory()->withDomain('beside.test')->create();

    expect(new BrandApplicationProvider()->findByKey((string) $brand->reverb_app_key)->id())->toBe($brand->getKey());
});

it('has no operator app when there is no APP_KEY to derive it from', function (): void {
    $operatorKey = (string) OperatorReverbApp::fromConfig(config())?->key;

    config(['app.key' => '', 'reverb.operator' => ['app_id' => null, 'key' => null, 'secret' => null]]);

    new BrandApplicationProvider()->findByKey($operatorKey);
})->throws(InvalidApplication::class);
