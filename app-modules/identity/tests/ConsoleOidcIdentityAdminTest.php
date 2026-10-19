<?php

declare(strict_types=1);

use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #534 spec §4 (last paragraph) and §7: the console user page shows the
 * `oidc` identity read-only and lets a holder of `identity.manage-console-sso`
 * remove it, audited. Host `admin.oidcuser.test`; `oidcUser*` names are
 * scoped to this file.
 */
const OIDC_USER_PAGES = 'http://admin.oidcuser.test/admin/users/';

beforeEach(function (): void {
    $this->operator = identityOidcOperator('admin.oidcuser.test');
    $this->admin = identityOidcConsoleAdmin($this->operator, ['platform.access-admin', 'identity.view-users', 'identity.manage-console-sso']);
    $this->staff = User::factory()->create();
    SocialIdentity::factory()->for($this->staff)->create([
        'provider' => 'oidc',
        'provider_user_id' => 'https://idp.test/|subject-1',
    ]);
});

it('shows the console identity read-only on the user page', function (): void {
    $this->actingAs($this->admin)->get(OIDC_USER_PAGES.$this->staff->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('consoleOidc.subject', 'https://idp.test/|subject-1')
            ->where('consoleOidc.linkedAt', fn ($at): bool => is_string($at) && $at !== '')
            ->where('canManageConsoleSso', true));

    $other = User::factory()->create();

    $this->actingAs($this->admin)->get(OIDC_USER_PAGES.$other->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('consoleOidc', null));
});

it('removes the connection and audits who did it', function (): void {
    $this->actingAs($this->admin)->delete(OIDC_USER_PAGES.$this->staff->getKey().'/console-oidc')
        ->assertRedirect(OIDC_USER_PAGES.$this->staff->getKey().'/edit');

    expect(SocialIdentity::query()->where('user_id', $this->staff->getKey())->where('provider', 'oidc')->exists())->toBeFalse();

    $entry = AuditLogEntry::query()->where('action', 'identity.console-oidc.identity-unlinked')->sole();
    expect($entry->subject_id)->toBe($this->staff->getKey())
        ->and($entry->actor_user_id)->toBe($this->admin->getKey());
});

it('needs the console sign-in capability to remove it', function (): void {
    $viewer = identityOidcConsoleAdmin($this->operator, ['platform.access-admin', 'identity.view-users']);

    $this->actingAs($viewer)->get(OIDC_USER_PAGES.$this->staff->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canManageConsoleSso', false));

    $this->actingAs($viewer)->delete(OIDC_USER_PAGES.$this->staff->getKey().'/console-oidc')
        ->assertForbidden();

    expect(SocialIdentity::query()->where('user_id', $this->staff->getKey())->where('provider', 'oidc')->exists())->toBeTrue();
});

it('says so when there was no connection to remove, and records nothing', function (): void {
    $other = User::factory()->create();

    $this->actingAs($this->admin)->delete(OIDC_USER_PAGES.$other->getKey().'/console-oidc')
        ->assertRedirect(OIDC_USER_PAGES.$other->getKey().'/edit');

    $toast = session(SessionKey::FLASH_DATA)['toast'] ?? null;

    expect($toast['message'] ?? null)->toBe(__('This account has no single sign-on connection to remove.'))
        ->and(AuditLogEntry::query()->where('action', 'identity.console-oidc.identity-unlinked')->exists())->toBeFalse();
});

it('shows no single sign-on card for an account without a connection', function (): void {
    $other = User::factory()->create();

    $this->actingAs($this->admin)->get(OIDC_USER_PAGES.$other->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('consoleOidc', null)
            ->where('canManageConsoleSso', true));
});

it('keeps an account outside the console scope out of reach of the unlink route', function (): void {
    $foreignBrand = Brand::factory()->for(Operator::factory()->create())->create();
    $outsider = User::factory()->create();
    (new BrandMembership(['user_id' => $outsider->getKey(), 'first_seen_at' => now()]))
        ->forceFill(['brand_id' => $foreignBrand->getKey()])
        ->save();
    SocialIdentity::factory()->for($outsider)->create([
        'provider' => 'oidc',
        'provider_user_id' => 'https://idp.test/|outsider',
    ]);

    $response = $this->actingAs($this->admin)->delete(OIDC_USER_PAGES.$outsider->getKey().'/console-oidc');

    expect($response->getStatusCode())->toBeIn([403, 404])
        ->and(SocialIdentity::query()->where('user_id', $outsider->getKey())->where('provider', 'oidc')->exists())->toBeTrue();
});
