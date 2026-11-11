<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;

/**
 * The sign-up form with its invisible guard (#767, D-BOT-02), in a real
 * browser: the hidden field and the signed time stamp ride along with the
 * form, a refusal shows its one message under the form and brings a fresh
 * stamp, and a person who simply fills the form in signs up.
 *
 * The minimum fill time is raised to a minute for the refusal and lowered to
 * zero for the success, so the test never sleeps.
 */
it('signs a person up and turns a bot-like submission away', function (): void {
    $this->withBrand();
    config(['identity.bot_guard.signup_form.enabled' => true, 'identity.bot_guard.signup_form.min_fill_seconds' => 60]);

    $page = browserOpen(browserUrl('/register'));

    $page->assertSee('Create an account')
        ->fill('name', 'Ada Lovelace')
        ->fill('username', 'ada-lovelace')
        ->fill('email', 'ada@example.test')
        ->fill('password', 'a-long-enough-password')
        ->fill('password_confirmation', 'a-long-enough-password');

    // The guard is on the page, and invisible: a hidden stamp and a field nobody sees.
    expect($page->page()->locator('input[type="hidden"][name="signup_stamp"]')->count())->toBe(1)
        ->and($page->page()->locator('input[name="homepage"]')->count())->toBe(1);

    // Too fast: refused with the neutral message, no account.
    browserPress($page, 'Create account');
    $page->assertSee('We could not complete your sign-up. Please reload the page and try again.');
    expect(User::where('email', 'ada@example.test')->exists())->toBeFalse();

    // A bot fills the hidden field: refused the same way.
    config(['identity.bot_guard.signup_form.min_fill_seconds' => 0]);
    $page->page()->evaluate("document.querySelector('input[name=\"homepage\"]').value = 'https://spam.example'");
    browserPress($page, 'Create account');
    $page->assertSee('We could not complete your sign-up. Please reload the page and try again.');
    expect(User::where('email', 'ada@example.test')->exists())->toBeFalse();

    // The person: the field is empty, the stamp on the page is the fresh one the refusal brought.
    $page->page()->evaluate("document.querySelector('input[name=\"homepage\"]').value = ''");
    $page->fill('password', 'a-long-enough-password')
        ->fill('password_confirmation', 'a-long-enough-password');
    browserPress($page, 'Create account');

    $page->assertPathBeginsWith('/email/verify')
        ->assertNoJavaScriptErrors();

    expect(User::where('email', 'ada@example.test')->exists())->toBeTrue();
});
