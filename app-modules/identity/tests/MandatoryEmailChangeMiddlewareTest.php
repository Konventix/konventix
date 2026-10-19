<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Identity\Http\Middleware\RedirectMandatoryEmailChange;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\PlaceholderEmail;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Models\Operator;
use Laravel\Fortify\Features;

/**
 * #529, U9: a marked or placeholder account whose session already exists
 * (remember-me) is sent to the address form once per session, on a plain
 * page request only. Tickets, the seat picker and the inbox stay reachable
 * afterwards. `mandatoryEmail*` helper names are scoped to this file.
 */
function mandatoryEmailPromptedSession(): array
{
    return [RedirectMandatoryEmailChange::SESSION_KEY => true];
}

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::emailVerification());
});

it('redirects a marked account once per session on a plain page request', function (): void {
    $this->withBrand();
    $this->actingAs(User::factory()->undeliverable()->create());

    $this->get(route('home.plain'))
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas('url.intended', route('home.plain'))
        ->assertSessionHas(RedirectMandatoryEmailChange::SESSION_KEY, true);

    $this->get(route('home.plain'))->assertOk();
});

it('redirects a placeholder account the same way', function (): void {
    $this->withBrand();
    $this->actingAs(User::factory()->unverified()->create([
        'email' => PlaceholderEmail::forSteam('76561198000000530'),
        'password' => null,
    ]));

    $this->get(route('home.plain'))->assertRedirect(route('verification.notice'));
    $this->get(route('home.plain'))->assertOk();
});

it('leaves an ordinary account, a verified account and a guest alone', function (): void {
    $this->withBrand();

    $this->get(route('home.plain'))->assertOk();

    $this->actingAs(User::factory()->create());
    $this->get(route('home.plain'))->assertOk()->assertSessionMissing(RedirectMandatoryEmailChange::SESSION_KEY);

    $this->actingAs(User::factory()->unverified()->create());
    $this->get(route('home.plain'))->assertOk()->assertSessionMissing(RedirectMandatoryEmailChange::SESSION_KEY);
});

it('keeps tickets, the seat picker and the inbox reachable once the prompt was shown', function (): void {
    $this->withBrand();
    $this->activateModule('admission');
    $this->activateModule('resources');
    $this->withSession(mandatoryEmailPromptedSession())
        ->actingAs(User::factory()->undeliverable()->create());

    $this->get(route('notifications.index'))->assertOk();
    $this->get(route('admission.tickets.mine'))->assertOk();

    // The seat picker (`resources.admission-seat.show`) is plain `auth`: for an
    // admission that does not exist it answers 404 from the controller - what
    // matters is that it is not the 302 to the address form.
    $this->get(route('resources.admission-seat.show', ['admission' => (string) Str::ulid()]))->assertNotFound();
});

it('never redirects JSON, Inertia partial reloads, prefetches, asset-like requests or non-GET requests', function (): void {
    $this->withBrand();
    $this->actingAs(User::factory()->undeliverable()->create());

    $this->getJson(route('notifications.feed'))->assertOk();

    $partial = $this->get(route('home.plain'), [
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'Welcome',
        'X-Inertia-Partial-Data' => 'status',
    ]);
    expect($partial->headers->get('Location'))->not->toBe(route('verification.notice'));

    $this->get(route('home.plain'), ['Purpose' => 'prefetch'])->assertOk();
    $this->get(route('home.plain'), ['Accept' => 'image/avif,image/webp,*/*;q=0.8'])->assertOk();
    // A routed non-document GET (a service worker script, a manifest) sends
    // `*/*` too; `Sec-Fetch-Dest` says it is no page.
    $this->get(route('home.plain'), ['Accept' => '*/*', 'Sec-Fetch-Dest' => 'serviceworker'])->assertOk();

    $post = $this->post(route('notifications.read-all'));
    expect($post->headers->get('Location'))->not->toBe(route('verification.notice'));

    // None of them used up the one prompt.
    expect(session()->has(RedirectMandatoryEmailChange::SESSION_KEY))->toBeFalse();
    $this->get(route('home.plain'))->assertRedirect(route('verification.notice'));
});

it('does not touch the form, the verification routes, logout, the legal texts or the consent routes', function (): void {
    $this->withBrand();
    $this->actingAs(User::factory()->undeliverable()->create());

    $this->get(route('verification.notice'))->assertOk();
    expect(session()->has(RedirectMandatoryEmailChange::SESSION_KEY))->toBeFalse();

    $required = $this->get(route('policies.required'));
    expect($required->headers->get('Location'))->not->toBe(route('verification.notice'));

    $this->get(route('verification.verify', ['id' => 'x', 'hash' => 'y']))->assertForbidden();
    expect(session()->has(RedirectMandatoryEmailChange::SESSION_KEY))->toBeFalse();

    $logout = $this->post(route('logout'));
    expect($logout->headers->get('Location'))->not->toBe(route('verification.notice'));
});

it('never redirects on the operator console host', function (): void {
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.mandatoryemail.test'])->save();
    $this->actingAs(User::factory()->undeliverable()->create());

    // The inbox runs on the admin host too (messaging routes).
    $this->get('http://admin.mandatoryemail.test/notifications')->assertOk();
    expect(session()->has(RedirectMandatoryEmailChange::SESSION_KEY))->toBeFalse();
});

it('sends no verification mail to a marked address, even when asked to resend', function (): void {
    $this->withBrand();
    Queue::fake();
    $this->actingAs(User::factory()->undeliverable()->create());

    $this->post(route('verification.send'))->assertRedirect(route('verification.notice'));

    Queue::assertNotPushed(SendQueuedMessage::class);
});

it('still resends the verification mail to an ordinary unverified account', function (): void {
    $this->withBrand();
    Queue::fake();
    $this->actingAs(User::factory()->unverified()->create());

    $this->post(route('verification.send'));

    Queue::assertPushed(SendQueuedMessage::class, fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'identity.verify-email');
});

it('redirects an Inertia visit once, although the browser sends Sec-Fetch-Dest empty, but not a partial reload', function (): void {
    $this->withBrand();
    // The asset version comes from a guest page load: a module test may not
    // reach into the host's HandleInertiaRequests (ArchitectureTest).
    $version = (string) ($this->get(route('home.plain'))->viewData('page')['version'] ?? '');
    $this->actingAs(User::factory()->undeliverable()->create());

    $headers = [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'Sec-Fetch-Dest' => 'empty',
        'Accept' => 'text/html, application/xhtml+xml',
    ];

    $partial = $this->get(route('home.plain'), [
        ...$headers,
        'X-Inertia-Partial-Component' => 'Welcome',
        'X-Inertia-Partial-Data' => 'status',
    ]);
    expect($partial->headers->get('Location'))->not->toBe(route('verification.notice'));
    expect(session()->has(RedirectMandatoryEmailChange::SESSION_KEY))->toBeFalse();

    $this->get(route('home.plain'), $headers)
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas(RedirectMandatoryEmailChange::SESSION_KEY, true);

    $this->get(route('home.plain'), $headers)->assertOk();
});
