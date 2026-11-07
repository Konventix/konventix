<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Ssr\SsrRenderFailed;
use Konventix\Admission\Actions\ClaimAdmission;
use Konventix\Admission\Actions\IssueAdmissionClaimLink;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Commerce\Models\Order;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Models\Registration;

/**
 * The dry run (slice 16): SXLan and Xpertise, end to end on seeded data.
 *
 * Every other test in this suite proves one screen against fixtures it built
 * for itself. This one proves that the screens exist *together* — that after
 * `konventix:seed` has run the two archetypes through the real Actions, every
 * page the console and the public site offer actually renders against what
 * came out. That is the difference the definition of done asks for, and it is
 * the class of failure unit-shaped tests never see: a controller that needs a
 * relation the seed does not produce, a page whose props were renamed, a
 * document renderer that only works on the fixture it was written against.
 *
 * The route table is the input, not a hand-kept list, so a screen added
 * without a thought for seeded data fails here the day it lands. Anything
 * genuinely not a screen is skipped by name, with the reason next to it.
 *
 * This does not replace an assistive-technology pass, and it is not a visual
 * check. It answers one question: does it come up.
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    // Every test here walks the same seeded instance and only reads it (a
    // claimed admission rolls back with its test), so the file seeds once
    // and shares it (#585): three seeds of the same answers were two thirds
    // of this file's time.
    dryRunSeed($this);

    dryRunSsrWatch()->exchangeArray([]);
    Illuminate\Support\Facades\Event::listen(SsrRenderFailed::class, function (SsrRenderFailed $failed): void {
        dryRunSsrWatch()[] = "{$failed->page['component']} ({$failed->page['url']}): {$failed->type->value} {$failed->error}";
    });
});

/**
 * The exception lists are spread over the modules, so nothing else notices a
 * route that was renamed or removed while its entry stayed behind — an entry
 * that skips nothing hides the next route that takes its name.
 */
it('declares only routes that exist', function (): void {
    $names = collect(Route::getRoutes()->getRoutes())
        ->map(fn (RoutingRoute $route): ?string => $route->getName())
        ->filter()
        ->values();
    $rules = dryRunModuleRules();
    $missing = [];

    foreach ([
        ...array_keys(dryRunSkippedRoutes()),
        ...$rules['redirectAllowed'],
        ...array_keys($rules['redirectTargets']),
        ...array_values($rules['redirectTargets']),
    ] as $name) {
        if (! $names->contains($name)) {
            $missing[] = $name;
        }
    }

    foreach (array_keys($rules['gated']) as $prefix) {
        if (! $names->contains(fn (string $name): bool => str_starts_with($name, $prefix))) {
            $missing[] = "{$prefix}*";
        }
    }

    expect($missing)->toBe([]);
});

/**
 * The operator console, against everything two seeded archetypes produced.
 *
 * One sweep, not two: the console is the operator's, not a brand's — the
 * admin host resolves no brand at all (ADR-0029) — so its screens see both
 * archetypes at once and the parameterised ones are pointed at the LAN.
 */
it('serves every operator console screen on seeded data', function () {
    $brand = Brand::query()->firstWhere('slug', 'sxlan');
    $admin = User::query()->firstWhere('email', 'admin@konventix.test');

    $routes = dryRunRoutes()->filter(dryRunIsConsoleRoute(...));

    // A console that lost its route group would otherwise pass this test by
    // having nothing to check. The floor is well under the current count —
    // it is here to catch a filter that stopped matching, not to be kept in
    // step with every new screen.
    expect($routes->count())->toBeGreaterThanOrEqual(40);

    $unresolved = [];

    foreach ($routes as $route) {
        $parameters = dryRunParameters($route, $brand);

        if ($parameters === null) {
            $unresolved[] = $route->getName();

            continue;
        }

        $url = dryRunUrl($route, [...$parameters, ...dryRunQueryDefaults($route)], 'admin.localhost');

        // getStatusCode(), not status(): the document and export routes
        // answer with a StreamedResponse, which TestResponse forwards to.
        $status = dryRunVisit($this, $admin, $url)->getStatusCode();

        $target = dryRunConsoleRedirectTargets()[(string) $route->getName()] ?? null;

        if ($target !== null) {
            $response = dryRunVisit($this, $admin, $url);
            $response->assertRedirect(dryRunUrl(app('router')->getRoutes()->getByName($target), $parameters, 'admin.localhost'));

            continue;
        }

        if (in_array((string) $route->getName(), dryRunConsoleRedirectAllowed(), true)) {
            expect($status)->toBeLessThan(400, "{$route->getName()} ({$url}) answered {$status}");

            continue;
        }

        // 200 exactly, not merely "not an error": the operator admin holds
        // every capability, so a redirect here is an authorization refusal
        // wearing a success code, and that is precisely the failure a
        // permission rename causes.
        expect($status)->toBe(200, "{$route->getName()} ({$url}) answered {$status}");
    }

    // Every console screen must have had seeded data to render: a screen the
    // demo cannot fill is a screen the dry run never actually tried.
    expect($unresolved)->toBe([]);

    if (dryRunSsrIsUp()) {
        expect(dryRunSsrWatch()->getArrayCopy())->toBe([]);
    }
});

/**
 * #672: the one console route that is a write rather than a screen. A seeded
 * event is started and its start undone through the real endpoints, as the
 * operator admin, and the dashboard offers the way back while it runs.
 */
it('starts a seeded event and takes the start back from the console', function () {
    $brand = Brand::query()->firstWhere('slug', 'sxlan');
    $admin = User::query()->firstWhere('email', 'admin@konventix.test');
    $event = Event::withoutBrandScope()->where('brand_id', $brand->getKey())->firstOrFail();
    $event->forceFill(['state' => 'published'])->save();

    $post = fn (string $name) => $this->actingAs($admin)->post(
        dryRunUrl(app('router')->getRoutes()->getByName($name), ['event' => $event->getKey()], 'admin.localhost'),
    );

    $post('admin.events.start')->assertRedirect();
    expect($event->refresh()->state->value)->toBe('running');

    $dashboard = dryRunUrl(app('router')->getRoutes()->getByName('admin.events.show'), ['event' => $event->getKey()], 'admin.localhost');
    expect(dryRunVisit($this, $admin, $dashboard)->viewData('page')['props']['transitions'])->toContain('undo-start');

    $post('admin.events.undo-start')->assertRedirect();
    expect($event->refresh()->state->value)->toBe('published');
});

/**
 * The public site and the account area, once per archetype — these screens
 * are brand-scoped, and a LAN and a fair do not carry the same things.
 */
it('serves every public and account screen for both archetypes', function (string $slug) {
    $brand = Brand::query()->firstWhere('slug', $slug);
    $host = $brand->domains()->value('host');
    // One member walks every account screen, so they have to own the rows
    // those screens are about: their own registration, and the data-subject
    // request whose archive `data-requests.download` streams. Both routes
    // authorize on ownership and 403 for anybody else, and picking the
    // member and the rows with separate unordered `first()` calls only ever
    // agreed about which person they meant by luck of row order.
    //
    // `firstOrFail` rather than a fallback: a seed that produces no such
    // person means these screens go unwalked, and a dry run that quietly
    // skips them is worth less than one that says so.
    $member = User::query()
        ->whereIn('id', BrandMembership::withoutBrandScope()
            ->where('brand_id', $brand->getKey())
            ->select('user_id'))
        ->whereIn('id', Registration::withoutBrandScope()
            ->where('brand_id', $brand->getKey())
            ->select('registrant_user_id'))
        ->whereIn('id', dryRunDownloadableRequests($brand)->select('subject_id'))
        // F5c: the member who bought the demo drinks walks, when they qualify
        // as the rest — so `/my/orders/{order}` renders a pickup code and QR.
        ->orderByRaw("case when id in (select payer_user_id from orders where fulfillment_type = 'pickup_at_event') then 0 else 1 end")
        ->orderBy('id')
        ->firstOrFail();

    // `admission.tickets.holder`'s `{admission}` (resolved below) authorizes
    // entirely on `holder_user_id` naming the signed-in account, and
    // `DemoAdmissionSeeder::seedClaimLinks()` claims exactly one admission on
    // purpose — for whichever member it seeds first, not necessarily the
    // member chosen above for their registration and their data request.
    // Claiming one here, through the same `ClaimAdmission` action a real
    // claim link redeems, is this test's own fixture rather than a resolver
    // papering over that seed gap: skipping the route instead would mean the
    // holder download is never exercised at all.
    if (! Admission::withoutBrandScope()->where('brand_id', $brand->getKey())->where('holder_user_id', $member->getKey())->exists()) {
        $unclaimed = Admission::withoutBrandScope()
            ->where('brand_id', $brand->getKey())
            ->whereNull('holder_user_id')
            ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
            ->first();

        if ($unclaimed !== null) {
            $link = app(IssueAdmissionClaimLink::class)->handle($unclaimed);
            app(ClaimAdmission::class)->handle($link->getKey(), $member->getKey());
        }
    }

    $routes = dryRunRoutes()
        ->reject(dryRunIsConsoleRoute(...))
        ->filter(fn (RoutingRoute $route): bool => dryRunIsReachableForBrand($route, $brand));

    expect($routes)->not->toBeEmpty();

    $unresolved = [];

    foreach ($routes as $route) {
        $parameters = dryRunParameters($route, $brand, $member);

        if ($parameters === null) {
            $unresolved[] = $route->getName();

            continue;
        }

        $url = dryRunUrl($route, [...$parameters, ...dryRunQueryDefaults($route)], $host);

        $status = dryRunVisit($this, $member, $url)->getStatusCode();

        // Not pinned to 200 the way the console is: a signed-in visitor is
        // *meant* to be redirected away from the login and registration
        // forms.
        expect($status)->toBeLessThan(400, "{$route->getName()} ({$url}) answered {$status} for {$slug}");
    }

    expect($unresolved)->toBe([]);

    if (dryRunSsrIsUp()) {
        expect(dryRunSsrWatch()->getArrayCopy())->toBe([]);
    }
})->with(['sxlan', 'xpertise']);

/**
 * The same walk as a guest, which is who server-side rendering is for: the
 * first paint of a visitor with no session, on the public, auth and static
 * screens of both archetypes. A route that needs a signed-in person answers
 * with a redirect and is not a render. The auth forms are named outright, as
 * a signed-in walk is redirected away from them, and the reset form takes
 * any token (it only reads the address from the query string).
 */
it('server-renders the public and auth screens for a guest', function (string $slug) {
    $brand = Brand::query()->firstWhere('slug', $slug);
    $host = $brand->domains()->value('host');

    $urls = collect(['login', 'register', 'forgot-password', 'reset-password/dry-run-token?email=guest@example.test'])
        ->map(fn (string $path): string => "http://{$host}/{$path}");

    foreach (dryRunRoutes()->reject(dryRunIsConsoleRoute(...))->filter(fn (RoutingRoute $route): bool => dryRunIsReachableForBrand($route, $brand)) as $route) {
        $parameters = dryRunParameters($route, $brand);

        if ($parameters !== null) {
            $urls->push(dryRunUrl($route, [...$parameters, ...dryRunQueryDefaults($route)], $host));
        }
    }

    $rendered = 0;

    foreach ($urls->unique() as $url) {
        $response = dryRunVisit($this, null, $url);

        if ($response->getStatusCode() === 200 && str_contains((string) $response->getContent(), 'data-page="app"')) {
            $rendered++;
        }
    }

    // A walk that reached no page proves nothing; the public site alone has
    // a dozen.
    expect($rendered)->toBeGreaterThanOrEqual(8);

    if (dryRunSsrIsUp()) {
        expect(dryRunSsrWatch()->getArrayCopy())->toBe([]);
    }
})->with(['sxlan', 'xpertise']);

/**
 * A German brand's server HTML is written in German formats (#653).
 *
 * The render process serves every visitor at once, and a date, a number or an
 * amount reads the language and the date settings of the render it is part of.
 * When those came from state the process shares, a German visitor's HTML came
 * out in English formats and then flashed to German when the browser
 * hydrated it, while every status check above stayed green. This reads what
 * the server wrote, with the page object (ISO dates and decimal strings by
 * design) taken out: no month name before the day, no US numeric date, no
 * euro sign before the digits, and at least one German date or amount, so a
 * walk that rendered nothing localised cannot pass.
 */
it('writes German formats into the server HTML of a German brand', function (): void {
    if (! dryRunSsrIsUp()) {
        $this->markTestSkipped('No SSR process answers; the merge-request pipeline runs this one.');
    }

    $brand = Brand::query()->firstWhere('slug', 'sxlan');
    $brand->forceFill(['locale' => 'de'])->save();
    $host = $brand->domains()->value('host');

    $english = [];
    $german = 0;

    foreach (['', 'events', 'shop', 'news'] as $path) {
        $response = dryRunVisit($this, null, "http://{$host}/{$path}");

        expect($response->getStatusCode())->toBe(200);

        $markup = preg_replace('/\sdata-page="[^"]*"/', '', (string) $response->getContent()) ?? '';
        $markup = preg_replace('#<script[^>]*type="application/json"[^>]*>.*?</script>#s', '', $markup) ?? $markup;

        if (preg_match('/\b\d{1,2}\.\d{1,2}\.\d{4}\b|\d,\d{2}\s€/u', $markup) === 1) {
            $german++;
        }

        foreach ([
            '/\b(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\.? \d{1,2}, \d{4}/',
            '#(?<![\d./])\d{1,2}/\d{1,2}/\d{4}\b#',
            '/€\d/u',
        ] as $pattern) {
            if (preg_match($pattern, $markup, $match) === 1) {
                $english[] = "/{$path}: {$match[0]}";
            }
        }
    }

    expect($english)->toBe([]);
    expect($german)->toBeGreaterThanOrEqual(1);
});
