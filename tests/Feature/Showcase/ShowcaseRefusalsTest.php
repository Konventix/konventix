<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandDomain;
use Konventix\Platform\Models\Operator;

/*
 * Where `konventix:seed --showcase` refuses (#631, D-DEMO-01, D-DEMO-05):
 * before anything is written, with a message that says why. No shared seed:
 * every test sets up the one situation it refuses and checks that nothing of
 * the showcase was created.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
});

function expectNoShowcaseSeededForTest(): void
{
    expect(User::query()->where('email', 'like', '%@demo.konventix.invalid')->exists())->toBeFalse()
        ->and(Event::withoutBrandScope()->where('slug', 'like', 'demo-%')->exists())->toBeFalse();
}

it('refuses to run in production', function (array $options) {
    $this->app['env'] = 'production';

    [$exitCode, $output] = runShowcaseSeedForTest($options);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('refuses to run in production')
        ->and(Brand::query()->where('slug', 'demo')->exists())->toBeFalse()
        ->and(User::query()->where('email', 'admin@konventix.test')->exists())->toBeFalse();

    expectNoShowcaseSeededForTest();
})->with([
    'on its own' => [[]],
    'with --default' => [['--default' => true]],
]);

it('refuses without an operator', function () {
    BrandDomain::query()->delete();
    Brand::query()->delete();
    Operator::query()->delete();

    [$exitCode, $output] = runShowcaseSeedForTest();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('No operator exists')
        ->and(Operator::query()->exists())->toBeFalse()
        ->and(Brand::query()->exists())->toBeFalse();
});

it('refuses several operators unless --operator names one that exists', function () {
    Operator::factory()->create(['admin_host' => 'second-admin.example']);

    [$exitCode, $output] = runShowcaseSeedForTest();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('2 operators exist; pass --operator=<ulid>');

    [$exitCode, $output] = runShowcaseSeedForTest(['--operator' => (string) Str::ulid()]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('No operator has the id');

    expectNoShowcaseSeededForTest();
});

it('refuses a demo brand that answers on another host', function () {
    $other = Brand::factory()->withDomain('elsewhere.example')->create(['slug' => 'demo', 'name' => 'Somebody else']);

    [$exitCode, $output] = runShowcaseSeedForTest();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('already exists and answers on elsewhere.example, not on demo.localhost')
        ->and($other->refresh()->name)->toBe('Somebody else')
        ->and($other->theme_tokens)->toBe([]);

    expectNoShowcaseSeededForTest();
});

it('refuses a host another brand answers on', function () {
    Brand::factory()->withDomain('demo.localhost')->create(['slug' => 'taken']);

    [$exitCode, $output] = runShowcaseSeedForTest();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('The host demo.localhost already belongs to another brand')
        ->and(Brand::query()->where('slug', 'demo')->exists())->toBeFalse();

    expectNoShowcaseSeededForTest();
});

it('refuses --fresh and --rush without --default', function (string $option) {
    $brands = Brand::query()->count();

    [$exitCode, $output] = runShowcaseSeedForTest([$option => true]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('--fresh and --rush need --default')
        ->and(Brand::query()->count())->toBe($brands);

    expectNoShowcaseSeededForTest();
})->with(['--fresh', '--rush']);
