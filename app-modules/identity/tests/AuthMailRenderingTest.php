<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Konventix\Identity\Data\EmailChangedMailData;
use Konventix\Identity\Data\PasswordResetMailData;
use Konventix\Identity\Data\VerifyEmailChangeMailData;
use Konventix\Identity\Data\VerifyEmailMailData;
use Konventix\Identity\Data\WelcomeMailData;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Mail\TemplatedMail;
use Konventix\Messaging\Templates\TemplateRenderer;
use Laravel\Fortify\Features;
use Spatie\LaravelData\Data;

/**
 * ADR-0048 point 5: the auth templates Identity registers
 * (`IdentityServiceProvider::registerMessageTemplates()`), rendered through
 * Messaging's own `TemplateRenderer` — the same instrument
 * `RegistrationMailsTest.php`'s `regMailsRender()` uses — in both registered
 * locales, plus one end-to-end send. `authMailRender*` helper names are
 * scoped to this file (.ai/rules/tests.md: Pest helper names are
 * process-global across every module's test files in one run).
 *
 * @return array{0: string, 1: string} subject, body
 */
function authMailRender(string $templateKey, Data $payload, string $locale): array
{
    $message = new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: (string) Str::ulid(),
        recipientId: (string) Str::ulid(),
        recipientEmail: 'recipient@example.test',
        recipientLocale: $locale,
        templateKey: $templateKey,
        payload: $payload,
        channel: Channel::Mail->value,
    );

    $rendered = app(TemplateRenderer::class)->render($message);

    return [$rendered->subject, $rendered->body];
}

it('renders identity.verify-email with the link and the validity, in both locales', function (): void {
    $payload = new VerifyEmailMailData(verifyUrl: 'https://brand.example.test/email/verify/01ABC/deadbeef?signature=abc123', validMinutes: 60);

    [$subjectDe, $bodyDe] = authMailRender('identity.verify-email', $payload, 'de');
    expect($subjectDe)->toBe('Bitte bestätige deine E-Mail-Adresse');
    expect($bodyDe)->toContain('href="'.$payload->verifyUrl.'"')
        ->and($bodyDe)->toContain('Minuten gültig');

    [$subjectEn, $bodyEn] = authMailRender('identity.verify-email', $payload, 'en');
    expect($subjectEn)->toBe('Please confirm your email address');
    expect($bodyEn)->toContain('href="'.$payload->verifyUrl.'"')
        ->and($bodyEn)->toContain('minutes');
});

/**
 * #648: the link for a changed address says the address changed and names
 * the brand — never the sign-up wording ("activate your account", "if you
 * did not create an account").
 */
it('renders identity.verify-email-change as an address change, with the brand, the link and the validity, in both locales', function (): void {
    $payload = new VerifyEmailChangeMailData(
        verifyUrl: 'https://brand.example.test/email/verify/01ABC/deadbeef?signature=abc123',
        validMinutes: 60,
        brandName: 'Konventix Con',
    );

    [$subjectDe, $bodyDe] = authMailRender('identity.verify-email-change', $payload, 'de');
    expect($subjectDe)->toBe('Bitte bestätige deine neue E-Mail-Adresse');
    expect($bodyDe)->toContain('deines Kontos bei Konventix Con wurde')
        ->and($bodyDe)->toContain('href="'.$payload->verifyUrl.'"')
        ->and($bodyDe)->toContain('Neue E-Mail-Adresse bestätigen')
        ->and($bodyDe)->toContain('60 Minuten gültig')
        ->and($bodyDe)->toContain('Falls du diese Änderung nicht veranlasst hast')
        ->and($bodyDe)->not->toContain('aktivieren')
        ->and($bodyDe)->not->toContain('kein Konto angelegt');

    [$subjectEn, $bodyEn] = authMailRender('identity.verify-email-change', $payload, 'en');
    expect($subjectEn)->toBe('Please confirm your new email address');
    expect($bodyEn)->toContain('your account at Konventix Con has')
        ->and($bodyEn)->toContain('href="'.$payload->verifyUrl.'"')
        ->and($bodyEn)->toContain('Confirm new email address')
        ->and($bodyEn)->toContain('60 minutes')
        ->and($bodyEn)->toContain('If you did not ask for this change')
        ->and($bodyEn)->not->toContain('activate')
        ->and($bodyEn)->not->toContain('did not create an account');
});

it('renders identity.email-changed with the new address and the settings link when there is one, in both locales', function (): void {
    $payload = new EmailChangedMailData(
        brandName: 'Konventix Con',
        email: 'new-address@example.test',
        settingsUrl: 'https://brand.example.test/settings/profile',
    );

    [$subjectDe, $bodyDe] = authMailRender('identity.email-changed', $payload, 'de');
    expect($subjectDe)->toBe('Deine neue E-Mail-Adresse ist bestätigt');
    expect($bodyDe)->toContain('Konto bei Konventix Con ist')
        ->and($bodyDe)->toContain('new-address@example.test')
        ->and($bodyDe)->toContain('href="https://brand.example.test/settings/profile"')
        ->and($bodyDe)->not->toContain('Willkommen');

    [$subjectEn, $bodyEn] = authMailRender('identity.email-changed', $payload, 'en');
    expect($subjectEn)->toBe('Your new email address is confirmed');
    expect($bodyEn)->toContain('account at Konventix Con is')
        ->and($bodyEn)->toContain('new-address@example.test')
        ->and($bodyEn)->toContain('href="https://brand.example.test/settings/profile"')
        ->and($bodyEn)->not->toContain('Welcome');

    $withoutLink = new EmailChangedMailData(brandName: 'Konventix Con', email: 'new-address@example.test', settingsUrl: null);

    [, $bodyDeNoLink] = authMailRender('identity.email-changed', $withoutLink, 'de');
    [, $bodyEnNoLink] = authMailRender('identity.email-changed', $withoutLink, 'en');
    expect($bodyDeNoLink)->not->toContain('Profileinstellungen')
        ->and($bodyEnNoLink)->not->toContain('profile settings');
});

it('renders identity.password-reset with the link and the validity, in both locales', function (): void {
    $payload = new PasswordResetMailData(resetUrl: 'https://brand.example.test/reset-password/plaintexttoken?email=ada%40example.test', validMinutes: 60);

    [$subjectDe, $bodyDe] = authMailRender('identity.password-reset', $payload, 'de');
    expect($subjectDe)->toBe('Passwort zurücksetzen');
    expect($bodyDe)->toContain('href="'.$payload->resetUrl.'"')
        ->and($bodyDe)->toContain('Minuten gültig');

    [$subjectEn, $bodyEn] = authMailRender('identity.password-reset', $payload, 'en');
    expect($subjectEn)->toBe('Reset password');
    expect($bodyEn)->toContain('href="'.$payload->resetUrl.'"')
        ->and($bodyEn)->toContain('minutes');
});

it('renders identity.welcome with the confirmation, the home link, and the shop paragraph when shopUrl is set, in both locales', function (): void {
    $payloadWithShop = new WelcomeMailData(brandName: 'Konventix Con', homeUrl: 'https://brand.example.test', shopUrl: 'https://brand.example.test/shop');

    [$subjectDe, $bodyDe] = authMailRender('identity.welcome', $payloadWithShop, 'de');
    expect($subjectDe)->toBe('Willkommen bei Konventix Con');
    expect($bodyDe)->toContain('Dein Konto ist bestätigt')
        ->and($bodyDe)->toContain('href="https://brand.example.test"')
        ->and($bodyDe)->toContain('href="https://brand.example.test/shop"')
        ->and($bodyDe)->toContain('Zum Shop');

    [$subjectEn, $bodyEn] = authMailRender('identity.welcome', $payloadWithShop, 'en');
    expect($subjectEn)->toBe('Welcome to Konventix Con');
    expect($bodyEn)->toContain('Your account is confirmed')
        ->and($bodyEn)->toContain('href="https://brand.example.test"')
        ->and($bodyEn)->toContain('href="https://brand.example.test/shop"')
        ->and($bodyEn)->toContain('Go to the shop');
});

it('renders identity.welcome without a shop paragraph when shopUrl is null, in both locales', function (): void {
    $payloadNoShop = new WelcomeMailData(brandName: 'Konventix Con', homeUrl: 'https://brand.example.test', shopUrl: null);

    [, $bodyDe] = authMailRender('identity.welcome', $payloadNoShop, 'de');
    expect($bodyDe)->toContain('Dein Konto ist bestätigt')
        ->and($bodyDe)->not->toContain('Zum Shop')
        ->and($bodyDe)->not->toContain('/shop');

    [, $bodyEn] = authMailRender('identity.welcome', $payloadNoShop, 'en');
    expect($bodyEn)->toContain('Your account is confirmed')
        ->and($bodyEn)->not->toContain('Go to the shop')
        ->and($bodyEn)->not->toContain('/shop');
});

it('sends an actual identity.verify-email mail end to end on registration', function (): void {
    $this->skipUnlessFortifyHas(Features::registration());
    // ADR-0068 §4–5: the new account has no locale of its own, so the mail
    // speaks the brand's — resolved by SendMessage at send time.
    $this->withBrand()->forceFill(['locale' => 'de'])->save();
    Mail::fake();

    $this->post(route('register.store'), [
        'name' => 'Ada Lovelace',
        'username' => 'ada-e2e',
        'email' => 'ada-e2e@example.test',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    Mail::assertSent(
        TemplatedMail::class,
        fn (TemplatedMail $mail): bool => $mail->hasTo('ada-e2e@example.test')
            && str_contains($mail->envelope()->subject, 'bestätige'),
    );
});
