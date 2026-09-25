<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\OutstandingConsents;
use Konventix\Identity\Models\User;

/**
 * GitLab #350 option A: a brand that requires agreement to a published
 * policy version asks for it on the signup form itself — one tick per
 * version — and the account is created together with those consents, so the
 * `require-consent` gate finds nothing outstanding on the first request.
 * Both ways into an account: the email form and the Steam completion step.
 */
function identitySignupConsentText(): PolicyVersion
{
    return PolicyVersion::factory()->for(Policy::factory()->privacy())->published()->create([
        'requires_consent' => true,
    ]);
}

/**
 * @return array<string, mixed>
 */
function identitySignupConsentEmailFields(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ada Lovelace',
        'username' => 'ada-lovelace',
        'email' => 'ada@example.test',
        'password' => 'password',
        'password_confirmation' => 'password',
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function identitySignupConsentSteamFields(array $overrides = []): array
{
    return array_merge([
        'name' => 'Grace Hopper',
        'username' => 'grace-hopper',
        'email' => 'grace@example.test',
    ], $overrides);
}

/** The route `ConsentGateTest` opts into the gate, standing in for any gated page. */
function identitySignupConsentGatedRoute(): void
{
    Route::middleware(['web', 'auth', 'require-consent'])
        ->get('/gated-fixture', fn (): string => 'through')
        ->name('gated.fixture');
}

it('hands the register page one entry per required version', function (): void {
    $this->withBrand();
    $version = identitySignupConsentText();

    $this->get('http://localhost/register')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('auth/Register')
            ->has('legalTexts', 1)
            ->where('legalTexts.0.id', $version->id)
            ->where('legalTexts.0.name', 'Privacy Policy')
            ->where('legalTexts.0.url', '/policies/privacy'));
});

it('refuses an email signup without the tick with a 422 on the version and creates no account', function (): void {
    $this->withBrand();
    $version = identitySignupConsentText();
    $before = User::query()->count();

    $this->postJson('http://localhost/register', identitySignupConsentEmailFields())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(["consents.{$version->id}"]);

    expect(User::query()->count())->toBe($before);
    $this->assertGuest();
});

it('creates the account and its consent in one go when the box is ticked', function (): void {
    $brand = $this->withBrand();
    $version = identitySignupConsentText();

    $this->post('http://localhost/register', identitySignupConsentEmailFields([
        'consents' => [$version->id => 'on'],
    ]));

    $this->assertAuthenticated();
    $user = User::query()->where('email', 'ada@example.test')->firstOrFail();
    $consents = Consent::withoutBrandScope()->get();

    expect($consents)->toHaveCount(1)
        ->and($consents[0]->subject_id)->toBe($user->id)
        ->and($consents[0]->policy_version_id)->toBe($version->id)
        ->and($consents[0]->capture_context)->toBe('signup')
        ->and($consents[0]->brand_id)->toBe($brand->id)
        ->and(app(OutstandingConsents::class)->forSubject($user->id))->toBeEmpty();
});

it('lets a freshly signed-up account through the consent gate', function (): void {
    $this->withBrand();
    $version = identitySignupConsentText();
    identitySignupConsentGatedRoute();

    $this->post('http://localhost/register', identitySignupConsentEmailFields([
        'consents' => [$version->id => 'on'],
    ]));
    $this->assertAuthenticated();

    $this->get('http://localhost/gated-fixture')
        ->assertOk()
        ->assertSee('through');
});

it('still sends an account that never agreed to the consent screen', function (): void {
    $this->withBrand();
    identitySignupConsentText();
    identitySignupConsentGatedRoute();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('http://localhost/gated-fixture')
        ->assertRedirect(route('policies.required'));
});

it('asks nothing and records nothing when the brand has no required text', function (): void {
    $this->withBrand();

    $this->get('http://localhost/register')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('legalTexts', []));

    $this->post('http://localhost/register', identitySignupConsentEmailFields());

    $this->assertAuthenticated();
    expect(Consent::withoutBrandScope()->count())->toBe(0);
});

it('records nothing for an address that already exists and answers the same way', function (): void {
    $this->withBrand();
    $version = identitySignupConsentText();
    User::factory()->create(['email' => 'ada@example.test']);

    $this->post('http://localhost/register', identitySignupConsentEmailFields([
        'consents' => [$version->id => 'on'],
    ]))->assertRedirect(route('dashboard', absolute: false));

    $this->assertGuest();
    expect(Consent::withoutBrandScope()->count())->toBe(0);
});

it('refuses a Steam signup without the tick and creates no account', function (): void {
    $this->withBrand();
    $version = identitySignupConsentText();

    $this->withSession(['identity.social.pending' => identityPendingSteamSignup()])
        ->postJson('http://localhost/auth/steam/complete', identitySignupConsentSteamFields())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(["consents.{$version->id}"]);

    expect(User::query()->where('email', 'grace@example.test')->exists())->toBeFalse();
    $this->assertGuest();
});

it('records the consent with a Steam signup and lets the account through the gate', function (): void {
    $this->withBrand();
    $version = identitySignupConsentText();
    identitySignupConsentGatedRoute();

    $this->withSession(['identity.social.pending' => identityPendingSteamSignup()])
        ->post('http://localhost/auth/steam/complete', identitySignupConsentSteamFields([
            'consents' => [$version->id => 'on'],
        ]))
        ->assertRedirect();

    $user = User::query()->where('email', 'grace@example.test')->firstOrFail();
    $consents = Consent::withoutBrandScope()->get();

    expect($consents)->toHaveCount(1)
        ->and($consents[0]->subject_id)->toBe($user->id)
        ->and($consents[0]->policy_version_id)->toBe($version->id)
        ->and($consents[0]->capture_context)->toBe('signup');

    $this->get('http://localhost/gated-fixture')
        ->assertOk()
        ->assertSee('through');
});

it('shows the Steam completion page the texts to agree to', function (): void {
    $this->withBrand();
    $version = identitySignupConsentText();

    $this->withSession(['identity.social.pending' => identityPendingSteamSignup()])
        ->get('http://localhost/auth/steam/complete')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('auth/CompleteSocialSignup')
            ->has('legalTexts', 1)
            ->where('legalTexts.0.id', $version->id));
});

/**
 * Review fix round 1: the form sends `consents` even when it shows no box —
 * `useForm({ consents: {} })` posts `{}` — so an empty value must not be
 * refused as a missing field.
 */
it('accepts an empty consents value when the brand has no required text', function (): void {
    $this->withBrand();

    $this->post('http://localhost/register', identitySignupConsentEmailFields([
        'consents' => [],
    ]))->assertSessionHasNoErrors();

    $this->assertAuthenticated();
    expect(Consent::withoutBrandScope()->count())->toBe(0);
});

it('accepts an empty JSON object for consents when the brand has no required text', function (): void {
    $this->withBrand();

    $this->postJson('http://localhost/register', identitySignupConsentEmailFields([
        'consents' => new stdClass,
    ]))->assertSuccessful();

    $this->assertAuthenticated();
});

it('refuses a consents value that is not a list of ticks with a 422, not a 500', function (): void {
    $this->withBrand();

    $this->postJson('http://localhost/register', identitySignupConsentEmailFields([
        'consents' => 'foo',
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['consents']);

    $this->assertGuest();
});

it('answers a duplicate address without the tick with the same 422 as a fresh one', function (): void {
    $this->withBrand();
    $version = identitySignupConsentText();
    User::factory()->create(['email' => 'ada@example.test']);

    $this->postJson('http://localhost/register', identitySignupConsentEmailFields())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(["consents.{$version->id}"]);

    expect(Consent::withoutBrandScope()->count())->toBe(0);
});

/**
 * #361: reka-ui's `CheckboxRoot` used to overwrite the consent box's
 * `aria-required="true"` with its own `required` prop (`false`), and passing
 * `required` instead would put a native `required` on the hidden input, which
 * blocks the submit with a browser bubble in place of the server's message.
 * The box is found by role and the hidden input by name, not by id — the
 * consent ids are renamed by the #180 wiring.
 */
it('tells assistive technology each consent box is required, without a native required', function (): void {
    $this->withBrand();
    identitySignupConsentText();

    $response = $this->get('http://localhost/register')->assertOk();

    // Holds without SSR: one required version, so one consent box.
    $response->assertInertia(fn ($page) => $page->has('legalTexts', 1));

    $html = inertiaSsrHtmlOrSkip($response);

    expect(preg_match('/<button[^>]*role="checkbox"[^>]*>/', $html, $box))->toBe(1);
    expect($box[0])->toContain('aria-required="true"');

    expect(preg_match('/<input[^>]*name="consents\[[^"]+\]"[^>]*>/', $html, $hidden))->toBe(1);
    expect($hidden[0])->not->toMatch('/\srequired(?=[\s=>])/');
});
