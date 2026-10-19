<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\ConsoleSso\ConsoleAccess;
use Konventix\Identity\ConsoleSso\OidcClient;
use Konventix\Identity\Http\Controllers\ConsoleOidcController;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Models\Brand;

/**
 * #534 spec §3–§4 and §9 "Routes 404 on brand hosts": the two routes end to
 * end against `IdentityFakeOidcProvider`. Host `admin.oidcflow.test`;
 * `oidcFlow*` names are scoped to this file.
 */
const OIDC_FLOW_BASE = 'http://admin.oidcflow.test';

beforeEach(function (): void {
    $this->operator = identityOidcOperator('admin.oidcflow.test');
    identityOidcMap('konventix-admins', identityOidcRole((string) $this->operator->getKey(), 'OIDC Flow Admin'));

    $this->idp = new IdentityFakeOidcProvider;
    $this->idp->configure();
    $this->idp->fake();
});

/**
 * Redirect, let the fake provider read it, then come back with a code.
 *
 * @param  array<string, string>  $callbackQuery  merged over code and state
 */
function oidcFlowSignIn(object $test, IdentityFakeOidcProvider $idp, array $callbackQuery = []): TestResponse
{
    $location = (string) $test->get(OIDC_FLOW_BASE.'/auth/oidc/redirect')->headers->get('Location');
    $query = $idp->acceptRedirect($location);
    $pending = session(ConsoleOidcController::PENDING_SESSION_KEY);

    return $test->withSession([ConsoleOidcController::PENDING_SESSION_KEY => $pending])
        ->get(OIDC_FLOW_BASE.'/auth/oidc/callback?'.http_build_query(array_merge(
            ['code' => 'code-1', 'state' => $query['state'] ?? ''],
            $callbackQuery,
        )));
}

it('routes /auth/oidc/* to the console controller, not to the social provider route', function (): void {
    foreach (['redirect', 'callback'] as $end) {
        $route = app('router')->getRoutes()->match(Request::create(OIDC_FLOW_BASE.'/auth/oidc/'.$end));

        expect($route->getName())->toBe('console-oidc.'.$end);
    }
});

it('sends the browser to the provider with PKCE and keeps state, nonce and verifier in the session', function (): void {
    $location = (string) $this->get(OIDC_FLOW_BASE.'/auth/oidc/redirect')->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $pending = session(ConsoleOidcController::PENDING_SESSION_KEY);

    expect($location)->toStartWith(IdentityFakeOidcProvider::ISSUER.'authorize?')
        ->and($query['state'])->toBe($pending['state'])
        ->and($query['nonce'])->toBe($pending['nonce'])
        ->and($query['code_challenge'])->toBe(OidcClient::codeChallenge($pending['verifier']))
        ->and($query['redirect_uri'])->toBe(OIDC_FLOW_BASE.'/auth/oidc/callback');
});

it('signs a mapped person in on the console without remembering them', function (): void {
    $response = oidcFlowSignIn($this, $this->idp);

    $user = User::query()->where('email', 'staff@example.test')->sole();

    $response->assertRedirect(OIDC_FLOW_BASE.'/admin')
        ->assertCookieMissing(auth()->guard('web')->getRecallerName());
    $this->assertAuthenticatedAs($user);
});

it('does not exist on a brand host', function (): void {
    Brand::factory()->for($this->operator)->withDomain('brand.oidcflow.test')->create(['slug' => 'oidcflow-brand']);

    $this->get('http://brand.oidcflow.test/auth/oidc/redirect')->assertNotFound();
    $this->get('http://brand.oidcflow.test/auth/oidc/callback?code=x&state=y')->assertNotFound();
});

it('does not exist while console sign-in is off', function (): void {
    $this->idp->configure(['enabled' => false]);

    $this->get(OIDC_FLOW_BASE.'/auth/oidc/redirect')->assertNotFound();
});

it('refuses a callback whose state does not match', function (): void {
    oidcFlowSignIn($this, $this->idp, ['state' => 'forged'])
        ->assertRedirect()
        ->assertSessionHasErrors('sso');

    $this->assertGuest();
    expect(User::query()->where('email', 'staff@example.test')->exists())->toBeFalse();
});

it('refuses a replayed callback without a second account or login', function (): void {
    oidcFlowSignIn($this, $this->idp);
    auth()->guard('web')->logout();

    $this->get(OIDC_FLOW_BASE.'/auth/oidc/callback?code=code-1&state=replayed')
        ->assertRedirect()
        ->assertSessionHasErrors('sso');

    $this->assertGuest();
    expect(User::query()->where('email', 'staff@example.test')->count())->toBe(1);
});

it('turns a provider error into a refusal, not a 500', function (): void {
    oidcFlowSignIn($this, $this->idp, ['error' => 'access_denied', 'code' => ''])
        ->assertRedirect()
        ->assertSessionHasErrors('sso');

    $this->assertGuest();
});

it('refuses a person whose groups map to no role and creates nothing', function (): void {
    $this->idp->claims = ['groups' => ['visitors']];

    oidcFlowSignIn($this, $this->idp)
        ->assertSessionHasErrors(['sso' => __('No console access is set up for your account.')]);

    $this->assertGuest();
    expect(User::query()->where('email', 'staff@example.test')->exists())->toBeFalse();
});

it('signs out again a person whose roles do not open the console', function (): void {
    identityOidcMap('viewers', identityOidcRole((string) $this->operator->getKey(), 'OIDC Viewer', ['identity.view-users']));
    $this->idp->claims = ['groups' => ['viewers']];

    oidcFlowSignIn($this, $this->idp)
        ->assertSessionHasErrors(['sso' => __('No console access is set up for your account.')]);

    $this->assertGuest();
});

it('refuses a token for another client at the callback', function (): void {
    $this->idp->claims = ['aud' => 'another-client'];

    oidcFlowSignIn($this, $this->idp)->assertSessionHasErrors('sso');

    $this->assertGuest();
});

it('says the provider is unreachable when discovery fails', function (): void {
    $this->idp->down = true;

    $this->get(OIDC_FLOW_BASE.'/auth/oidc/redirect')
        ->assertRedirect()
        ->assertSessionHasErrors(['sso' => __('The sign-in service cannot be reached right now. Try again later.')]);
});

it('offers the button on the console login page and nowhere else', function (): void {
    $this->get(OIDC_FLOW_BASE.'/login')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/Login')
            ->where('consoleSso.buttonLabel', 'Single Sign-On')
            ->where('consoleSso.ssoOnly', false)
            ->where('consoleSso.available', true));

    $this->app->forgetScopedInstances();
    $this->withBrand();

    $this->get('http://localhost/login')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('consoleSso', null));
});

it('marks the button unavailable while the provider cannot be reached', function (): void {
    $this->idp->down = true;

    $this->get(OIDC_FLOW_BASE.'/login')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('consoleSso.available', false));
});

it('knows who may enter the console after a sync', function (): void {
    $access = app(ConsoleAccess::class);
    $brand = Brand::factory()->for($this->operator)->create();
    [$admin, $viewer, $nobody, $brandCrew] = User::factory()->count(4)->create()->all();

    app(AssignRoleToUser::class)->handle(identityOidcRole((string) $this->operator->getKey(), 'Access'), (string) $admin->getKey());
    app(AssignRoleToUser::class)->handle(identityOidcRole((string) $this->operator->getKey(), 'View only', ['identity.view-users']), (string) $viewer->getKey());
    app(AssignRoleToUser::class)->handle(identityOidcRole((string) $brand->getKey(), 'Brand access'), (string) $brandCrew->getKey());

    expect($access->reachable($this->operator, $admin))->toBeTrue()
        ->and($access->reachable($this->operator, $viewer))->toBeFalse()
        ->and($access->reachable($this->operator, $nobody))->toBeFalse()
        ->and($access->reachable($this->operator, $brandCrew))->toBeTrue();
});

it('uses the state once: the same callback replayed after a success is refused', function (): void {
    $location = (string) $this->get(OIDC_FLOW_BASE.'/auth/oidc/redirect')->headers->get('Location');
    $query = $this->idp->acceptRedirect($location);
    $callback = OIDC_FLOW_BASE.'/auth/oidc/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]);

    $this->get($callback)->assertRedirect(OIDC_FLOW_BASE.'/admin');
    auth()->guard('web')->logout();

    $this->get($callback)->assertRedirect()->assertSessionHasErrors('sso');

    $this->assertGuest();
    expect(User::query()->where('email', 'staff@example.test')->count())->toBe(1);
});

it('removes state, nonce and verifier from the session on first use, even when the callback is refused', function (): void {
    $this->get(OIDC_FLOW_BASE.'/auth/oidc/redirect');
    $pending = session(ConsoleOidcController::PENDING_SESSION_KEY);

    expect($pending)->toHaveKeys(['state', 'nonce', 'verifier', 'started_at']);

    $this->get(OIDC_FLOW_BASE.'/auth/oidc/callback?code=code-1&state=forged')->assertSessionHasErrors('sso');

    expect(session()->has(ConsoleOidcController::PENDING_SESSION_KEY))->toBeFalse();
});

it('hands the PKCE verifier to the token endpoint and to nobody else', function (): void {
    $location = (string) $this->get(OIDC_FLOW_BASE.'/auth/oidc/redirect')->headers->get('Location');
    $verifier = (string) session(ConsoleOidcController::PENDING_SESSION_KEY)['verifier'];
    $query = $this->idp->acceptRedirect($location);

    expect($location)->not->toContain($verifier);

    $response = $this->get(OIDC_FLOW_BASE.'/auth/oidc/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]));

    expect((string) $response->headers->get('Location'))->not->toContain($verifier);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/token') && str_contains($request->body(), 'code_verifier='.$verifier));
});

it('refuses a callback that arrives after the sign-in expired', function (): void {
    $location = (string) $this->get(OIDC_FLOW_BASE.'/auth/oidc/redirect')->headers->get('Location');
    $query = $this->idp->acceptRedirect($location);

    $this->travel(11)->minutes();

    $this->get(OIDC_FLOW_BASE.'/auth/oidc/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]))
        ->assertSessionHasErrors('sso');

    $this->assertGuest();
});

it('throttles the callback with a 429 after thirty attempts a minute', function (): void {
    for ($attempt = 0; $attempt < 30; $attempt++) {
        $this->get(OIDC_FLOW_BASE.'/auth/oidc/callback?code=x&state=y')->assertRedirect();
    }

    $this->get(OIDC_FLOW_BASE.'/auth/oidc/callback?code=x&state=y')->assertStatus(429);
});

it('keeps the console sign-in out of the bucket the social sign-in routes share per address', function (): void {
    // Brand-host social sign-ins and the console's own routes come from the
    // same address (a venue, an office): exhausting one must not lock the other.
    for ($attempt = 0; $attempt < 12; $attempt++) {
        $this->get(OIDC_FLOW_BASE.'/auth/steam/redirect');
    }

    $this->get(OIDC_FLOW_BASE.'/auth/oidc/callback?code=x&state=y')->assertRedirect();
});

it('asks for no Konventix two-factor challenge after a single sign-on, even for an account with two-factor on', function (): void {
    User::factory()->create([
        'email' => 'staff@example.test',
        'two_factor_secret' => encrypt('SECRET'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])),
        'two_factor_confirmed_at' => now(),
    ]);

    oidcFlowSignIn($this, $this->idp)->assertRedirect(OIDC_FLOW_BASE.'/admin');

    $this->assertAuthenticated();
    expect(session()->has('login.id'))->toBeFalse();
});

it('links an existing account by its verified address, then refuses it when its groups open nothing', function (): void {
    $existing = User::factory()->create(['email' => 'staff@example.test']);
    $this->idp->claims = ['groups' => ['visitors']];

    oidcFlowSignIn($this, $this->idp)
        ->assertRedirect()
        ->assertSessionHasErrors(['sso' => __('No console access is set up for your account.')]);

    $this->assertGuest();
    expect(User::query()->where('email', 'staff@example.test')->count())->toBe(1)
        ->and(identityOidcRolesOf($existing))->toBe([]);
});

it('lands on the console dashboard when the remembered URL belongs to another host', function (): void {
    Brand::factory()->for($this->operator)->withDomain('brand.oidcflow.test')->create(['slug' => 'oidcflow-brand-intended']);
    $location = (string) $this->get(OIDC_FLOW_BASE.'/auth/oidc/redirect')->headers->get('Location');
    $query = $this->idp->acceptRedirect($location);

    $this->withSession(['url.intended' => 'http://brand.oidcflow.test/somewhere'])
        ->get(OIDC_FLOW_BASE.'/auth/oidc/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]))
        ->assertRedirect(OIDC_FLOW_BASE.'/admin');
});

it('returns to a remembered console URL', function (): void {
    $location = (string) $this->get(OIDC_FLOW_BASE.'/auth/oidc/redirect')->headers->get('Location');
    $query = $this->idp->acceptRedirect($location);

    $this->withSession(['url.intended' => OIDC_FLOW_BASE.'/admin/users'])
        ->get(OIDC_FLOW_BASE.'/auth/oidc/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]))
        ->assertRedirect(OIDC_FLOW_BASE.'/admin/users');
});
