<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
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
    $operatorApp = OperatorReverbApp::fromConfig(config());

    config(['app.key' => '', 'reverb.operator' => ['app_id' => null, 'key' => null, 'secret' => null]]);
    $provider = new BrandApplicationProvider;

    // Only the localhost brand from TestCase::setUp() remains.
    expect($provider->all()->map->id()->all())->toBe(Brand::query()->pluck('id')->all());

    expect(fn () => $provider->findByKey((string) $operatorApp?->key))->toThrow(InvalidApplication::class)
        ->and(fn () => $provider->findById((string) $operatorApp?->id))->toThrow(InvalidApplication::class);
});

it('serves an override-only operator app when APP_KEY is empty', function (): void {
    Operator::query()->firstOrFail()->forceFill(['admin_host' => 'admin.override.test'])->save();
    config(['app.key' => '', 'reverb.operator' => ['app_id' => 'pinned-id', 'key' => 'pinned-key', 'secret' => 'pinned-secret']]);

    $application = new BrandApplicationProvider()->findByKey('pinned-key');

    expect($application->id())->toBe('pinned-id')
        ->and($application->secret())->toBe('pinned-secret')
        ->and($application->allowedOrigins())->toBe(['admin.override.test']);
});

it('leaves an operator without an admin host out of the allowed origins, and normalises the others', function (): void {
    Operator::query()->firstOrFail()->forceFill(['admin_host' => 'Admin.Mixed.test:8443'])->save();
    Operator::factory()->create(['admin_host' => null]);
    $operatorApp = OperatorReverbApp::fromConfig(config());

    // Reverb compares the Origin's bare host: lowercase, no port; the null row is dropped.
    expect(new BrandApplicationProvider()->findByKey((string) $operatorApp?->key)->allowedOrigins())
        ->toBe(['admin.mixed.test']);
});

it('runs no operators query for a brand lookup', function (): void {
    $brand = Brand::factory()->withDomain('noquery.test')->create();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    new BrandApplicationProvider()->findByKey((string) $brand->reverb_app_key);
    new BrandApplicationProvider()->findById($brand->getKey());

    expect(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, '"operators"') || str_contains($sql, '`operators`')))->toBeEmpty()
        ->and($queries)->not->toBeEmpty();
});
