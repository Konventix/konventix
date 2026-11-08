<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Konventix\Platform\Analytics\AnalyticsGoals;
use Konventix\Platform\Analytics\UrlMasker;

/**
 * The masking guard (#90, D-ANA-02): what Plausible is told about a page is
 * the route's pattern, and a parameter survives only as a public slug on the
 * allow-list. This walks EVERY GET route the application has, so a route
 * added tomorrow cannot leak an id, a token or a reference by existing.
 */

/** A value no real data could be mistaken for, per parameter name. */
function maskingSentinel(string $parameter): string
{
    return 'zz-sentinel-'.strtolower($parameter).'-9d41';
}

/** @return list<string> the parameter names of a URI pattern */
function maskingParameters(string $uri): array
{
    preg_match_all('/\{(\w+)(?::\w+)?\??\}/', $uri, $matches);

    return $matches[1];
}

it('masks every parameter of every GET route unless it is an allow-listed public slug', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => in_array('GET', $route->methods(), true));

    expect($routes->count())->toBeGreaterThan(100);

    $leaks = [];
    $open = 0;

    foreach ($routes as $route) {
        $name = $route->getName();
        $allowed = UrlMasker::PUBLIC_SLUGS[$name ?? ''] ?? [];
        $parameters = collect(maskingParameters($route->uri()))->mapWithKeys(fn (string $p): array => [$p => maskingSentinel($p)])->all();

        $masked = UrlMasker::mask($route->uri(), $name, $parameters);

        if (str_contains($masked, '{') || str_contains($masked, '}')) {
            $leaks[] = "{$route->uri()}: placeholder left in {$masked}";
        }

        foreach ($parameters as $parameter => $sentinel) {
            $kept = str_contains($masked, $sentinel);

            // The sentinel has dashes and lower-case letters, i.e. slug-shaped.
            if ($kept && ! in_array($parameter, $allowed, true)) {
                $leaks[] = "{$route->uri()} ({$name}): {$parameter} leaks as {$masked}";
            }

            if (! $kept && ! str_contains($masked, ':'.$parameter) && ! str_contains($route->uri(), '{'.$parameter.'?}')) {
                $leaks[] = "{$route->uri()}: {$parameter} is neither kept nor masked in {$masked}";
            }

            $open += $kept ? 1 : 0;
        }
    }

    expect($leaks)->toBe([])->and($open)->toBeGreaterThan(5);
});

it('allow-lists only routes and parameters that exist, so a rename cannot leave a stale entry', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())->keyBy(fn (RoutingRoute $route): string => (string) $route->getName());

    foreach (UrlMasker::PUBLIC_SLUGS as $name => $parameters) {
        expect($routes->has($name))->toBeTrue("route {$name} is allow-listed but does not exist");

        foreach ($parameters as $parameter) {
            expect(maskingParameters($routes[$name]->uri()))->toContain($parameter);
        }
    }
});

it('keeps a public slug and masks ids, tokens and references', function (): void {
    expect(UrlMasker::mask('events/{event:slug}', 'event.show', ['event' => 'summer-lan-2026']))->toBe('/events/summer-lan-2026')
        ->and(UrlMasker::mask('events/{event:slug}/calendar.ics', 'event.calendar', ['event' => 'summer-lan-2026']))->toBe('/events/:event/calendar.ics')
        ->and(UrlMasker::mask('my/orders/{order}', 'commerce.mine.show', ['order' => '01HZX3K9V8Q1M2N3P4R5S6T7UW']))->toBe('/my/orders/:order')
        ->and(UrlMasker::mask('reset-password/{token}', 'password.reset', ['token' => 'abcdef']))->toBe('/reset-password/:token')
        ->and(UrlMasker::mask('gallery/{slug}/{image?}', 'gallery.show', ['slug' => 'party-2025', 'image' => '01HZX3K9V8Q1M2N3P4R5S6T7UW']))->toBe('/gallery/party-2025/:image')
        ->and(UrlMasker::mask('gallery/{slug}/{image?}', 'gallery.show', ['slug' => 'party-2025']))->toBe('/gallery/party-2025')
        ->and(UrlMasker::mask('/', 'home', []))->toBe('/');
});

it('refuses an id-shaped or odd value even in an allow-listed slug position', function (): void {
    expect(UrlMasker::mask('events/{event:slug}', 'event.show', ['event' => '01HZX3K9V8Q1M2N3P4R5S6T7UW']))->toBe('/events/:event')
        ->and(UrlMasker::mask('events/{event:slug}', 'event.show', ['event' => 'a b@example.org']))->toBe('/events/:event')
        ->and(UrlMasker::mask('events/{event:slug}', 'event.show', ['event' => str_repeat('a', 81)]))->toBe('/events/:event')
        ->and(UrlMasker::mask('events/{event:slug}', null, ['event' => 'summer-lan']))->toBe('/events/:event');
});

it('keeps only utm and ref from a query, with plain short values, and drops the fragment', function (): void {
    expect(UrlMasker::cleanUrl('https://shop.test/events/x?utm_source=mail&utm_medium=email&token=SECRET&ref=friend&email=a%40b.de#top'))
        ->toBe('https://shop.test/events/x?utm_source=mail&utm_medium=email&ref=friend')
        ->and(UrlMasker::cleanUrl('https://shop.test/?ref=a%40b.de'))->toBe('https://shop.test/')
        ->and(UrlMasker::cleanUrl('javascript:alert(1)'))->toBeNull()
        ->and(UrlMasker::cleanUrl('/relative'))->toBeNull();
});

it('names the goals only on routes that exist', function (): void {
    $names = collect(Route::getRoutes()->getRoutes())->map(fn (RoutingRoute $route): ?string => $route->getName())->filter();

    foreach (array_keys(AnalyticsGoals::ROUTE_GOALS) as $name) {
        expect($names->contains($name))->toBeTrue("goal route {$name} does not exist");
    }
});
