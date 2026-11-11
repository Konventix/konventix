<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;

/**
 * The ALTCHA widget on the sign-up and sign-in forms (#770), in a real
 * browser: the widget fetches its challenge, solves it in a worker without
 * anyone clicking, and the form's submit goes through. The difficulty is set
 * low here; what is under test is the wiring (CSP, workers, the hidden
 * field, Inertia navigation), not the cost.
 */
beforeEach(function (): void {
    $this->withBrand();
    config(['altcha.signup' => true, 'altcha.login' => true, 'altcha.cost' => 100, 'altcha.max_number' => 200]);
});

it('signs a person up with the widget solving by itself', function (): void {
    $page = browserOpen(browserUrl('/register'));

    $page->assertSee('Create an account')
        ->fill('name', 'Ada Lovelace')
        ->fill('username', 'ada-lovelace')
        ->fill('email', 'ada@example.test')
        ->fill('password', 'a-long-enough-password')
        ->fill('password_confirmation', 'a-long-enough-password');

    // The button stays disabled until the widget has finished; Playwright's
    // click waits for it, so no click can race the solve.
    browserPress($page, 'Create account');

    $page->assertPathIs('/email/verify')->assertNoJavaScriptErrors();

    expect(User::query()->where('email', 'ada@example.test')->exists())->toBeTrue();
});

it('asks for the widget at sign-in only after three wrong passwords', function (): void {
    User::factory()->create(['email' => 'grace@example.test']);

    $page = browserOpen(browserUrl('/login'));

    foreach (range(1, 3) as $ignored) {
        $page->assertDontSee('Security check')
            ->fill('email', 'grace@example.test')
            ->fill('password', 'wrong-password');
        browserPress($page, 'Log in');
        $page->assertSee('These credentials do not match our records.');
    }

    // The page the third refusal landed on is the one that now carries the widget.
    $page->assertPresent('[data-test="altcha"]');

    $page->fill('email', 'grace@example.test')->fill('password', 'password');
    browserPress($page, 'Log in');

    $page->assertPathIs('/')->assertNoJavaScriptErrors();
});
