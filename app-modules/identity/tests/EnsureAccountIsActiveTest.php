<?php

declare(strict_types=1);

use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\User;

/**
 * #432: a session that outlives its account's `Active` state ends on the
 * next request, whichever way the state changed.
 */
it('keeps an active account signed in', function (): void {
    $this->withBrand();

    $this->actingAs(User::factory()->create())->get('/settings')->assertOk();
    $this->assertAuthenticated();
});

it('keeps a just-registered account signed in', function (): void {
    $this->withBrand();

    $this->post('http://localhost/register', [
        'name' => 'Fresh Signup',
        'username' => 'fresh-signup',
        'email' => 'fresh-signup@example.test',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);
    $this->assertAuthenticated();

    $this->get('http://localhost/settings')->assertOk();
    $this->assertAuthenticated();
});

it('signs a locked account out on its next request', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $this->actingAs($user);
    $user->forceFill(['state' => AccountState::Locked])->save();

    $this->get('/settings')->assertRedirect('/login');
    $this->assertGuest();
});

it('signs a merged account out on its next request', function (): void {
    $this->withBrand();
    $survivor = User::factory()->create();
    $user = User::factory()->create();
    $this->actingAs($user);
    $user->forceFill(['state' => AccountState::Merged, 'merged_into_user_id' => $survivor->getKey()])->save();

    $this->get('/settings')->assertRedirect('/login');
    $this->assertGuest();
});

it('answers a JSON request of a locked account with 401', function (): void {
    $this->withBrand();
    $this->actingAs(User::factory()->locked()->create());

    $this->getJson('/settings')->assertUnauthorized();
});

it('lets a public page render signed out for a locked account instead of failing', function (): void {
    $this->withBrand();
    $this->actingAs(User::factory()->locked()->create());

    $this->get('/login')->assertOk();
    $this->assertGuest();
});
