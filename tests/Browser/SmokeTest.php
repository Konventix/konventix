<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Storage;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Models\Registration;
use Tests\TestCase;

/**
 * The smoke test (#754): every operator console screen and every public and
 * account screen of both seeded archetypes, opened in a real browser.
 *
 * The page list is the route table's, exactly as `DryRunTest` takes it, with
 * the same seed and the same parameter binding (`tests/DryRunHelpers.php`), so
 * a screen added tomorrow is opened tomorrow without editing this file. What
 * this proves that `DryRunTest` cannot: the page's JavaScript loads, hydrates
 * and runs. A split chunk that 404s, a component that throws on mount or a
 * rejected promise on load shows up here and nowhere in the HTTP-level suite.
 *
 * A route that is not an HTML page (a download, an export, a JSON poll) is
 * recognised by its answer and left to `DryRunTest`, which already requires
 * it to answer.
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    dryRunSeed($this);
});

/**
 * Whether the app answers `$url` for `$user` with an Inertia page, i.e. with
 * something a browser has a page to run for.
 */
function smokeIsPage(TestCase $test, ?User $user, string $url): bool
{
    $response = dryRunVisit($test, $user, $url);

    if ($response->getStatusCode() !== 200 || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
        return false;
    }

    return str_contains((string) $response->getContent(), 'data-page="app"');
}

it('opens every operator console screen without a JavaScript or console error', function (): void {
    $brand = Brand::query()->firstWhere('slug', 'sxlan');
    $admin = User::query()->firstWhere('email', 'admin@konventix.test');

    $this->actingAs($admin);

    // As in production, where the console is rendered by the browser alone
    // (`INERTIA_SSR_CONSOLE`, ADR-0049 §6). phpunit.xml switches it on so
    // that DryRunTest renders every console screen on the server, and a
    // browser hydrating server-rendered console markup reports mismatches
    // no operator ever sees.
    config(['inertia.ssr.console' => false]);

    $failures = [];
    $opened = 0;

    foreach (dryRunRoutes()->filter(dryRunIsConsoleRoute(...)) as $route) {
        /** @var RoutingRoute $route */
        $parameters = dryRunParameters($route, $brand);

        if ($parameters === null) {
            continue;
        }

        $url = dryRunUrl($route, [...$parameters, ...dryRunQueryDefaults($route)], 'admin.localhost');

        if (! smokeIsPage($this, $admin, $url)) {
            continue;
        }

        $opened++;

        if (($problems = browserProblems(browserUrlFrom($url))) !== []) {
            $failures[] = "{$route->getName()} ({$url}):\n    ".implode("\n    ", $problems);
        }
    }

    // A filter that stopped matching would pass by opening nothing.
    expect($opened)->toBeGreaterThanOrEqual(40);
    expect($failures)->toBe([]);
});

it('opens every public and account screen of a brand without a JavaScript or console error', function (string $slug): void {
    $brand = Brand::query()->firstWhere('slug', $slug);
    $host = $brand->domains()->value('host');

    // The member DryRunTest walks the account screens as: someone with a
    // registration, so the order, ticket and seat pages have something to show.
    $member = User::query()
        ->whereIn('id', BrandMembership::withoutBrandScope()->where('brand_id', $brand->getKey())->select('user_id'))
        ->whereIn('id', Registration::withoutBrandScope()->where('brand_id', $brand->getKey())->select('registrant_user_id'))
        ->orderBy('id')
        ->firstOrFail();

    $this->actingAs($member);

    $failures = [];
    $opened = 0;

    $routes = dryRunRoutes()
        ->reject(dryRunIsConsoleRoute(...))
        ->filter(fn (RoutingRoute $route): bool => dryRunIsReachableForBrand($route, $brand));

    foreach ($routes as $route) {
        $parameters = dryRunParameters($route, $brand, $member);

        if ($parameters === null) {
            continue;
        }

        $url = dryRunUrl($route, [...$parameters, ...dryRunQueryDefaults($route)], $host);

        if (! smokeIsPage($this, $member, $url)) {
            continue;
        }

        $opened++;

        if (($problems = browserProblems(browserUrlFrom($url))) !== []) {
            $failures[] = "{$route->getName()} ({$url}):\n    ".implode("\n    ", $problems);
        }
    }

    expect($opened)->toBeGreaterThanOrEqual(10);
    expect($failures)->toBe([]);
})->with(['sxlan', 'xpertise']);
