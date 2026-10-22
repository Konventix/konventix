<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Environment\InstanceVersion;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;

/**
 * Which build this instance runs (D-PLT-16, D-PLT-17, D-PLT-18): one reader
 * of the configured version, two forms of it. The exact one is for the
 * console, the machine and the cache keys; every other viewer gets
 * Major.Minor.
 */
function instanceVersion(): InstanceVersion
{
    return app(InstanceVersion::class);
}

/** A person who may enter the operator console, and the host to enter it on. */
function instanceVersionConsoleAdmin(string $host): User
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    PermissionModel::query()->firstOrCreate(['name' => 'platform.access-admin', 'guard_name' => 'web']);

    $role = Role::query()->create([
        'name' => 'Version Reader',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo('platform.access-admin');

    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $admin;
}

/*
|--------------------------------------------------------------------------
| The service
|--------------------------------------------------------------------------
*/

it('answers the version as configured', function (): void {
    config(['app.version' => '0.34.2']);

    expect(instanceVersion()->full())->toBe('0.34.2');

    config(['app.version' => 'v0.34.2-rc.1']);

    expect(instanceVersion()->full())->toBe('v0.34.2-rc.1');
});

it('names the version dev when none is configured', function (mixed $configured): void {
    config(['app.version' => $configured]);

    expect(instanceVersion()->full())->toBe('dev')
        ->and(instanceVersion()->public())->toBe('dev');
})->with(['empty' => '', 'null' => null, 'not a string' => 34]);

it('shows a SemVer to the public as Major.Minor', function (string $configured, string $expected): void {
    config(['app.version' => $configured]);

    expect(instanceVersion()->public())->toBe($expected);
})->with([
    'plain' => ['0.34.2', '0.34'],
    'first patch' => ['0.34.0', '0.34'],
    'a v prefix' => ['v0.34.2', '0.34'],
    'a pre-release' => ['0.34.0-rc.1', '0.34'],
    'a pre-release with hyphens' => ['0.34.0-dev-2.build', '0.34'],
    'build metadata' => ['1.0.0+20261021', '1.0'],
    'both' => ['10.20.30-alpha.1+exp.sha.5114f85', '10.20'],
    'no patch' => ['0.34', '0.34'],
    'a major past one digit' => ['12.7.0', '12.7'],
    'whitespace around it' => [' 0.34.2 ', '0.34'],
]);

it('shows anything that is not a SemVer as dev, a commit hash included', function (string $configured): void {
    config(['app.version' => $configured]);

    expect(instanceVersion()->public())->toBe('dev');
})->with([
    'dev' => 'dev',
    'a full commit' => 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012',
    'a short commit' => 'f3b9c2a1',
    'a digit-only commit' => '1234567',
    'a branch' => 'feat-instance-version',
    'a dated build' => 'nightly-2026-10-21',
    'four numbers' => '1.2.3.4',
    'a leading zero' => '01.2.3',
    'a dangling pre-release' => '0.34.2-',
    'a major only' => '34',
    'text after the numbers' => '0.34.2 final',
]);

it('never lets the exact version through the public form', function (): void {
    config(['app.version' => '0.34.2-rc.1+sha.abc1234']);

    expect(instanceVersion()->public())->toBe('0.34')
        ->and(instanceVersion()->public())->not->toContain('2')
        ->and(instanceVersion()->full())->toBe('0.34.2-rc.1+sha.abc1234');
});

it('answers the commit, shortened for display', function (): void {
    config(['app.commit' => '  f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012 ']);

    expect(instanceVersion()->commit())->toBe('f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012')
        ->and(instanceVersion()->shortCommit())->toBe('f3b9c2a1')
        ->and(instanceVersion()->shortCommit())->toHaveLength(InstanceVersion::SHORT_COMMIT_LENGTH);
});

it('keeps a commit shorter than the display length whole', function (): void {
    config(['app.commit' => 'abc12']);

    expect(instanceVersion()->shortCommit())->toBe('abc12');
});

it('has no commit when the build passed none', function (mixed $configured): void {
    config(['app.commit' => $configured]);

    expect(instanceVersion()->commit())->toBeNull()
        ->and(instanceVersion()->shortCommit())->toBeNull();
})->with(['unset' => null, 'empty' => '', 'blank' => '   ', 'not a string' => 7]);

it('reads the build date as an instant in UTC', function (): void {
    config(['app.build_date' => '2026-10-21T14:03:09+02:00']);

    $date = instanceVersion()->buildDate();

    expect($date)->not->toBeNull()
        ->and($date->toIso8601ZuluString())->toBe('2026-10-21T12:03:09Z')
        ->and($date->getTimezone()->getName())->toBe('UTC');
});

it('has no build date when the build passed none or an unreadable one', function (mixed $configured): void {
    config(['app.build_date' => $configured]);

    expect(instanceVersion()->buildDate())->toBeNull();
})->with(['unset' => null, 'empty' => '', 'blank' => ' ', 'not a date' => 'last tuesday-ish?', 'not a string' => 12]);

it('hands the console everything in one value', function (): void {
    config([
        'app.version' => '0.34.2',
        'app.commit' => 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012',
        'app.build_date' => '2026-10-21T12:03:09Z',
    ]);

    expect(instanceVersion()->details()->toArray())->toBe([
        'version' => '0.34.2',
        'commit' => 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012',
        'shortCommit' => 'f3b9c2a1',
        'builtAt' => '2026-10-21T12:03:09Z',
    ]);
});

it('is one instance the whole request, and still follows the config', function (): void {
    expect(app(InstanceVersion::class))->toBe(app(InstanceVersion::class));

    config(['app.version' => '1.2.3']);
    $before = instanceVersion()->public();
    config(['app.version' => '1.3.0']);

    expect($before)->toBe('1.2')
        ->and(instanceVersion()->public())->toBe('1.3');
});

/*
|--------------------------------------------------------------------------
| Public: Major.Minor and nothing else (D-PLT-16)
|--------------------------------------------------------------------------
*/

it('shares only Major.Minor with a brand-facing page', function (): void {
    config(['app.version' => '0.34.2', 'app.commit' => 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012', 'app.build_date' => '2026-10-21T12:03:09Z']);
    $this->withBrand();

    $this->get('/')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $props = $page->toArray()['props'];
            $everything = json_encode($props, JSON_THROW_ON_ERROR);

            // The footer's version is a block in a column (D-PLT-18), not a
            // shared prop; `InstanceVersionBlockTest` covers what it shows.
            expect($props['footer'])->not->toHaveKey('version')
                // The ribbon is public on a non-production instance.
                ->and($props['environment']['release'])->toBe('0.34')
                ->and($props['admin'] ?? null)->toBeNull()
                ->and($everything)->not->toContain('0.34.2')
                ->and($everything)->not->toContain('f3b9c2a1')
                ->and($everything)->not->toContain('2026-10-21T12:03:09');
        });
});

it('shows a commit-hash build as dev on a brand-facing page', function (): void {
    config(['app.version' => 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012']);
    $this->withBrand();

    $this->get('/')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('environment.release', 'dev'));
});

/*
|--------------------------------------------------------------------------
| The console shows the exact build (D-PLT-18)
|--------------------------------------------------------------------------
*/

it('shows the exact version, commit and build date to a signed-in console user', function (): void {
    config([
        'app.version' => '0.34.2',
        'app.commit' => 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012',
        'app.build_date' => '2026-10-21T12:03:09Z',
    ]);
    $admin = instanceVersionConsoleAdmin('admin.instance-version.test');

    $this->actingAs($admin)
        ->get('http://admin.instance-version.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.instance.version', '0.34.2')
            ->where('admin.instance.commit', 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012')
            ->where('admin.instance.shortCommit', 'f3b9c2a1')
            ->where('admin.instance.builtAt', '2026-10-21T12:03:09Z'));
});

it('tells the console a build that passed no commit or date by leaving them out', function (): void {
    config(['app.version' => 'dev', 'app.commit' => null, 'app.build_date' => null]);
    $admin = instanceVersionConsoleAdmin('admin.instance-bare.test');

    $this->actingAs($admin)
        ->get('http://admin.instance-bare.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.instance.version', 'dev')
            ->where('admin.instance.commit', null)
            ->where('admin.instance.shortCommit', null)
            ->where('admin.instance.builtAt', null));
});

it('keeps the exact build off the console sign-in page, where the visitor is nobody yet', function (): void {
    config(['app.version' => '0.34.2', 'app.commit' => 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012']);
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.instance-guest.test'])->save();

    $this->get('http://admin.instance-guest.test/login')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $props = $page->toArray()['props'];
            $everything = json_encode($props, JSON_THROW_ON_ERROR);

            // The console shell data is present here (the operator's name),
            // and the build is not part of it.
            expect($props['admin'])->not->toBeNull()
                ->and($props['admin']['instance'])->toBeNull()
                ->and($everything)->not->toContain('0.34.2')
                ->and($everything)->not->toContain('f3b9c2a1');
        });
});

it('keeps the exact build from a signed-in person who may not enter the console', function (): void {
    config(['app.version' => '0.34.2', 'app.commit' => 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012']);
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.instance-member.test'])->save();
    $member = User::factory()->create();

    // Account settings answer on the console host for anyone signed in, with
    // the console's shell data around them.
    $this->actingAs($member)
        ->get('http://admin.instance-member.test/settings/profile')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $props = $page->toArray()['props'];

            expect($props['admin'])->not->toBeNull()
                ->and($props['admin']['instance'])->toBeNull()
                ->and(json_encode($props, JSON_THROW_ON_ERROR))->not->toContain('f3b9c2a1');
        });
});

/*
|--------------------------------------------------------------------------
| The cache keys keep the FULL version (D-PLT-16)
|--------------------------------------------------------------------------
*/

it('names the full version in the brand cache key', function (): void {
    config(['app.version' => '0.34.2']);
    $cache = app(BrandCache::class);
    $cache->remember('b1', 'k', fn (): string => 'x');
    $version = $cache->version('b1');

    // The entry is BrandCache's stale-while-revalidate envelope (D-PLT-15): `value` is what was remembered.
    expect(Cache::store(config('cache.brand_store'))->get("brand-cache:b1:v{$version}:0.34.2:k")['value'] ?? null)->toBe('x')
        ->and(Cache::store(config('cache.brand_store'))->get("brand-cache:b1:v{$version}:0.34:k"))->toBeNull();
});

it('names the full version in a scoped brand cache key', function (): void {
    config(['app.version' => '0.34.2']);
    $cache = app(BrandCache::class);
    $cache->rememberIn('b1', 'shop', 'k', fn (): string => 'x');
    $version = $cache->version('b1');
    $scopeVersion = $cache->scopeVersion('b1', 'shop');

    expect(Cache::store(config('cache.brand_store'))->get("brand-cache:b1:v{$version}:0.34.2:s:shop:{$scopeVersion}:k")['value'] ?? null)->toBe('x');
});

it('does not serve one patch release a value cached by the next', function (): void {
    $cache = app(BrandCache::class);

    config(['app.version' => '0.34.2']);
    $first = $cache->remember('b1', 'k', fn (): string => 'shape of 0.34.2');

    config(['app.version' => '0.34.3']);
    $second = $cache->remember('b1', 'k', fn (): string => 'shape of 0.34.3');

    // Same Major.Minor, so the public form is identical; the keys are not.
    expect($first)->toBe('shape of 0.34.2')
        ->and($second)->toBe('shape of 0.34.3')
        ->and(instanceVersion()->public())->toBe('0.34');
});

it('keeps a cached guest page apart per patch release too', function (): void {
    config([
        'cache.stores.page-cache-version' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'page-cache-version',
        'platform.page_cache.enabled' => true,
        'security.csp.mode' => 'enforce',
        'app.version' => '0.34.2',
    ]);
    app()->forgetScopedInstances();
    $this->withBrand();
    ContentEntry::factory()->published()->create(['title' => 'Versioned headline']);

    $this->get('/news')->assertOk()->assertHeader('X-Page-Cache', 'miss');

    app()->forgetScopedInstances();
    Feature::flushCache();
    $this->get('/news')->assertOk()->assertHeader('X-Page-Cache', 'hit');

    // The page the visitor sees is the same for 0.34.3, but a pod running
    // 0.34.3 must not read what 0.34.2 wrote: its props may differ in shape.
    config(['app.version' => '0.34.3']);
    app()->forgetScopedInstances();
    Feature::flushCache();
    $this->get('/news')->assertOk()->assertHeader('X-Page-Cache', 'miss');
});

/*
|--------------------------------------------------------------------------
| The other readers take it from here
|--------------------------------------------------------------------------
*/

it('hands the metrics the full version', function (): void {
    config(['app.version' => '0.34.2', 'health.endpoint_secret' => 'version-metrics-secret']);

    $this->withHeader('X-Health-Secret', 'version-metrics-secret')
        ->get('/metrics')
        ->assertOk()
        ->assertSee('konventix_build_info{version="0.34.2"} 1', escape: false);
});
