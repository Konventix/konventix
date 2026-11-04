<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Enums\LawfulBasis;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Identity\Database\Factories\UserFactory;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\PlaceholderEmail;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Models\Operator;
use Laravel\Fortify\Features;
use PragmaRX\Google2FA\Google2FA;

/**
 * #529: an account whose address stopped receiving mail lands on the address
 * form after every kind of login, and the address it types becomes the login
 * identifier. `mandatoryEmail*` helper names are scoped to this file
 * (.ai/rules/tests.md).
 */
function mandatoryEmailMarkedAccount(array $attributes = []): User
{
    return User::factory()->undeliverable()->create([
        'email' => 'old.mail@hochschule.test',
        ...$attributes,
    ]);
}

function mandatoryEmailConsentText(): PolicyVersion
{
    return PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create([
        'version' => 'terms-v1',
        'requires_consent' => true,
        'lawful_basis' => LawfulBasis::Contract,
    ]);
}

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::emailVerification());
});

it('sends a marked password account to the address form after login and keeps where it was headed', function (): void {
    $this->withBrand();
    $user = mandatoryEmailMarkedAccount();

    $this->withSession(['url.intended' => 'http://localhost/settings/profile'])
        ->post(route('login'), ['email' => 'old.mail@hochschule.test', 'password' => 'password'])
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas('url.intended', 'http://localhost/settings/profile');

    $this->assertAuthenticatedAs($user);
});

it('leaves a login on the operator console host to the intended console URL', function (): void {
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.mandatoryemail.test'])->save();
    mandatoryEmailMarkedAccount();

    $this->withSession(['url.intended' => 'http://admin.mandatoryemail.test/admin/users'])
        ->post('http://admin.mandatoryemail.test/login', ['email' => 'old.mail@hochschule.test', 'password' => 'password'])
        ->assertRedirect('http://admin.mandatoryemail.test/admin/users');
});

it('does not redirect a JSON login', function (): void {
    $this->withBrand();
    mandatoryEmailMarkedAccount();

    $this->postJson(route('login'), ['email' => 'old.mail@hochschule.test', 'password' => 'password'])
        ->assertOk();
});

it('renders the undeliverable variant with the masked address for a password account', function (): void {
    $this->withBrand();

    $this->actingAs(mandatoryEmailMarkedAccount())
        ->get(route('verification.notice'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/SetEmail')
            ->where('variant', 'undeliverable')
            ->where('maskedEmail', 'ol***@hochschule.test')
            ->where('hasPassword', true));
});

it('gives an account that is both placeholder and marked the placeholder variant', function (): void {
    $this->withBrand();
    $user = User::factory()->undeliverable()->create([
        'email' => PlaceholderEmail::forSteam('76561198000000529'),
        'password' => null,
    ]);

    $this->actingAs($user)
        ->get(route('verification.notice'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/SetEmail')
            ->where('variant', 'placeholder')
            ->where('maskedEmail', null)
            ->where('hasPassword', false));
});

it('still shows the plain verification notice to an ordinary unverified account', function (): void {
    $this->withBrand();

    $this->actingAs(User::factory()->unverified()->create())
        ->get(route('verification.notice'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/VerifyEmail'));
});

it('swaps the address: link to the new one, mark gone, new address is the login identifier', function (): void {
    $this->withBrand();
    Queue::fake();
    $user = mandatoryEmailMarkedAccount();

    $this->actingAs($user)
        ->from(route('verification.notice'))
        ->post(route('account-email.store'), ['email' => 'new.mail@example.test'])
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas('status', 'verification-link-sent');

    $user->refresh();
    expect($user->email)->toBe('new.mail@example.test')
        ->and($user->email_undeliverable_at)->toBeNull()
        ->and($user->email_undeliverable_reason)->toBeNull()
        ->and($user->mustChangeEmail())->toBeFalse()
        ->and($user->hasVerifiedEmail())->toBeFalse();

    $pushed = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'identity.verify-email',
    );
    expect($pushed)->toHaveCount(1)
        ->and($pushed->first()->message->recipientEmail)->toBe('new.mail@example.test');

    auth()->logout();
    $this->flushSession();

    $this->post(route('login'), ['email' => 'old.mail@hochschule.test', 'password' => 'password'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();

    $this->post(route('login'), ['email' => 'new.mail@example.test', 'password' => 'password']);
    $this->assertAuthenticatedAs($user);

    // A password reset reaches the new address, not the old one.
    auth()->logout();
    $this->flushSession();
    Queue::fake();

    $this->post(route('password.email'), ['email' => 'old.mail@hochschule.test']);
    Queue::assertNotPushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'identity.password-reset',
    );

    $this->post(route('password.email'), ['email' => 'new.mail@example.test']);
    $resets = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'identity.password-reset',
    );
    expect($resets)->toHaveCount(1)
        ->and($resets->first()->message->recipientEmail)->toBe('new.mail@example.test');
});

/**
 * #648: a marked account that had confirmed its old address is changing an
 * address, not signing up — the link says so (`SetAccountEmail`).
 */
it('sends the change wording when a marked account that confirmed its old address sets a new one', function (): void {
    $this->withBrand();
    Queue::fake();
    $user = mandatoryEmailMarkedAccount(['email_first_verified_at' => now()->subYear()]);

    $this->actingAs($user)
        ->from(route('verification.notice'))
        ->post(route('account-email.store'), ['email' => 'new.mail@example.test'])
        ->assertRedirect(route('verification.notice'));

    $links = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'identity.verify-email-change',
    );
    expect($links)->toHaveCount(1)
        ->and($links->first()->message->recipientEmail)->toBe('new.mail@example.test');
    Queue::assertNotPushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'identity.verify-email',
    );
});

it('refuses the marked address, whatever its case', function (string $typed): void {
    $this->withBrand();
    Queue::fake();
    $user = mandatoryEmailMarkedAccount();

    $this->actingAs($user)
        ->from(route('verification.notice'))
        ->post(route('account-email.store'), ['email' => $typed])
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHasErrors('email');

    expect($user->fresh()->email)->toBe('old.mail@hochschule.test')
        ->and($user->fresh()->isEmailUndeliverable())->toBeTrue();
    Queue::assertNotPushed(SendQueuedMessage::class);
})->with([
    'same case' => ['old.mail@hochschule.test'],
    'different case' => ['Old.Mail@Hochschule.TEST'],
]);

it('still refuses the address form to an account that is neither placeholder nor marked', function (): void {
    $this->withBrand();
    $user = User::factory()->unverified()->create(['email' => 'real@example.test']);

    $this->actingAs($user)
        ->post(route('account-email.store'), ['email' => 'other@example.test'])
        ->assertForbidden();
});

it('sends a marked Steam account to the same form', function (): void {
    $this->withBrand();
    $user = mandatoryEmailMarkedAccount(['password' => null]);
    SocialIdentity::factory()->for($user)->create([
        'provider' => 'steam',
        'provider_user_id' => '76561198000000529',
    ]);

    identityCallbackFrom($this, '76561198000000529')
        ->assertRedirect(route('verification.notice'));

    expect(auth()->id())->toBe($user->getKey());

    $this->get(route('verification.notice'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/SetEmail')
            ->where('variant', 'undeliverable')
            ->where('hasPassword', false));
});

it('sends a marked account with two-factor authentication to the form after the challenge', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    $this->withBrand();
    $user = User::factory()->withTwoFactor()->undeliverable()->create(['email' => 'old.mail@hochschule.test']);

    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));

    $code = app(Google2FA::class)->getCurrentOtp(UserFactory::twoFactorSecret());

    $this->post(route('two-factor.login.store'), ['code' => $code])
        ->assertRedirect(route('verification.notice'));

    $this->assertAuthenticatedAs($user);
});

it('lets the consent screen win, then the middleware catches the next page request', function (): void {
    $this->withBrand();
    $user = mandatoryEmailMarkedAccount();
    mandatoryEmailConsentText();

    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('policies.required', absolute: false));

    // What the consent screen sends the person to afterwards.
    $this->get(route('home.plain'))->assertRedirect(route('verification.notice'));
});
