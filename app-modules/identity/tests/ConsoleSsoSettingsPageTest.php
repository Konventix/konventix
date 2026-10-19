<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Actions\SaveConsoleOidcSettings;
use Konventix\Identity\ConsoleSso\ConsoleOidcSettings;
use Konventix\Identity\Models\ConsoleOidcRoleMapping;
use Konventix\Identity\Models\ConsoleOidcSetting;
use Konventix\Platform\Models\Brand;

/**
 * #534 spec §6.3, §7 and §9 "settings page secret never in props;
 * capability required; audit entries". Host `admin.ssopage.test`;
 * `ssoPage*` names are scoped to this file.
 */
const SSO_PAGE_URL = 'http://admin.ssopage.test/admin/settings/console-sso';

const SSO_PAGE_TEST_FAILED = 'The connection test failed. Check the issuer URL and that the identity provider is reachable.';

beforeEach(function (): void {
    $this->operator = identityOidcOperator('admin.ssopage.test');
    $this->admin = identityOidcConsoleAdmin($this->operator, ['platform.access-admin', 'identity.manage-console-sso', 'platform.manage-roles']);

    $this->idp = new IdentityFakeOidcProvider;
    $this->idp->configure(['enabled' => false]);
    $this->idp->fake();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ssoPageForm(array $overrides = []): array
{
    return array_merge([
        'enabled' => null,
        'enforce' => null,
        'issuer' => null,
        'clientId' => null,
        'clientSecret' => null,
        'removeClientSecret' => false,
        'scopes' => null,
        'buttonLabel' => null,
        'groupsClaim' => null,
    ], $overrides);
}

it('shows each value with its source and never the secret', function (): void {
    ConsoleOidcSetting::factory()->create(['client_secret' => 'db-only-secret', 'button_label' => 'Staff login']);

    $this->actingAs($this->admin)->get(SSO_PAGE_URL)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/settings/ConsoleSso')
            ->where('settings.buttonLabel', 'Staff login')
            ->where('settings.issuer', null)
            ->where('settings.clientSecret', null)
            ->where('status.issuer', IdentityFakeOidcProvider::ISSUER)
            ->where('status.sources.issuer', 'environment')
            ->where('status.sources.button_label', 'database')
            ->where('status.sources.client_secret', 'database')
            ->where('status.hasClientSecret', true)
            ->where('status.configured', true)
            ->where('status.configEnabled', false)
            ->where('status.breakGlassEmails', [])
            ->where('status.callbackUrl', 'http://admin.ssopage.test/auth/oidc/callback'))
        ->assertDontSee('db-only-secret');
});

it('lists the operator and brand roles with their brand', function (): void {
    $brand = Brand::factory()->for($this->operator)->create(['name' => 'SSO Page Brand']);
    identityOidcRole((string) $brand->getKey(), 'Brand Crew');

    $this->actingAs($this->admin)->get(SSO_PAGE_URL)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('roles', fn ($roles): bool => collect($roles)->contains(fn (array $role): bool => $role['name'] === 'Brand Crew' && $role['brandName'] === 'SSO Page Brand')
                && collect($roles)->contains(fn (array $role): bool => $role['brandId'] === null)));
});

it('needs the console sign-in capability', function (): void {
    $viewer = identityOidcConsoleAdmin($this->operator, ['platform.access-admin', 'identity.view-users']);

    $this->actingAs($viewer)->get(SSO_PAGE_URL)->assertForbidden();
    $this->actingAs($viewer)->put(SSO_PAGE_URL, ssoPageForm(['buttonLabel' => 'x']))->assertForbidden();
    $this->actingAs($viewer)->put(SSO_PAGE_URL.'/mappings', ['mappings' => []])->assertForbidden();
    $this->actingAs($viewer)->postJson(SSO_PAGE_URL.'/test', [])->assertForbidden();

    expect(ConsoleOidcSetting::query()->exists())->toBeFalse();
});

it('saves overrides, encrypts the secret and audits without its value', function (): void {
    $this->actingAs($this->admin)
        ->put(SSO_PAGE_URL, ssoPageForm(['enforce' => false, 'clientId' => 'console-client', 'clientSecret' => 'new-secret', 'buttonLabel' => 'Authentik']))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $row = ConsoleOidcSetting::query()->sole();
    expect($row->client_id)->toBe('console-client')
        ->and($row->client_secret)->toBe('new-secret')
        ->and($row->enforce)->toBeFalse()
        ->and($row->enabled)->toBeNull();

    $entry = AuditLogEntry::query()->where('action', 'identity.console-sso.settings-saved')->sole();
    expect($entry->context)->toMatchArray(['client_secret' => 'set'])
        ->and((string) $entry->context['changed'])->toContain('client_id')
        ->and((string) json_encode($entry->context))->not->toContain('new-secret')
        ->and($entry->actor_user_id)->toBe($this->admin->getKey());
});

it('drops the console secret so the configuration applies again', function (): void {
    ConsoleOidcSetting::factory()->create(['client_secret' => 'db-only-secret']);

    $this->actingAs($this->admin)
        ->put(SSO_PAGE_URL, ssoPageForm(['removeClientSecret' => true]))
        ->assertSessionHasNoErrors();

    app()->forgetScopedInstances();
    $settings = app(ConsoleOidcSettings::class);

    expect(ConsoleOidcSetting::query()->sole()->client_secret)->toBeNull()
        ->and($settings->source('client_secret'))->toBe(ConsoleOidcSettings::SOURCE_ENVIRONMENT)
        ->and(AuditLogEntry::query()->where('action', 'identity.console-sso.settings-saved')->sole()->context)
        ->toMatchArray(['client_secret' => 'removed']);
});

it('refuses to switch console sign-in on while discovery fails', function (): void {
    $this->idp->down = true;

    $this->actingAs($this->admin)
        ->put(SSO_PAGE_URL, ssoPageForm(['enabled' => true]))
        ->assertSessionHasErrors('enabled');

    expect(ConsoleOidcSetting::query()->exists())->toBeFalse();
});

it('switches console sign-in on when discovery works', function (): void {
    $this->actingAs($this->admin)
        ->put(SSO_PAGE_URL, ssoPageForm(['enabled' => true]))
        ->assertSessionHasNoErrors();

    expect(ConsoleOidcSetting::query()->sole()->enabled)->toBeTrue();
});

it('refuses an issuer that is not an https URL', function (): void {
    $this->actingAs($this->admin)
        ->put(SSO_PAGE_URL, ssoPageForm(['issuer' => 'http://insecure.test/']))
        ->assertSessionHasErrors('issuer');
});

it('saves the mapping, derives the brand from the role and audits added and removed rows', function (): void {
    $operatorRole = identityOidcRole((string) $this->operator->getKey(), 'Console Crew');
    $brand = Brand::factory()->for($this->operator)->create();
    $brandRole = identityOidcRole((string) $brand->getKey(), 'Brand Crew');

    $this->actingAs($this->admin)->put(SSO_PAGE_URL.'/mappings', ['mappings' => [
        ['group' => 'crew', 'roleId' => (string) $operatorRole->getKey()],
        ['group' => 'brand-crew', 'roleId' => (string) $brandRole->getKey()],
    ]])->assertSessionHasNoErrors();

    expect(ConsoleOidcRoleMapping::query()->where('group', 'crew')->value('brand_id'))->toBeNull()
        ->and(ConsoleOidcRoleMapping::query()->where('group', 'brand-crew')->value('brand_id'))->toBe((string) $brand->getKey());

    $this->actingAs($this->admin)->put(SSO_PAGE_URL.'/mappings', ['mappings' => [
        ['group' => 'crew', 'roleId' => (string) $operatorRole->getKey()],
    ]])->assertSessionHasNoErrors();

    expect(ConsoleOidcRoleMapping::query()->pluck('group')->all())->toBe(['crew']);

    $last = AuditLogEntry::query()->where('action', 'identity.console-sso.mappings-saved')->orderByDesc('occurred_at')->orderByDesc('id')->first();
    expect((string) $last?->context['removed'])->toContain('brand-crew');
});

it('refuses a role from outside this operator', function (): void {
    $other = identityOidcOperator('admin.ssopage-other.test');
    $foreign = identityOidcRole((string) $other->getKey(), 'Foreign Admin');

    $this->actingAs($this->admin)->put(SSO_PAGE_URL.'/mappings', ['mappings' => [
        ['group' => 'crew', 'roleId' => (string) $foreign->getKey()],
    ]])->assertSessionHasErrors('mappings.0.roleId');

    expect(ConsoleOidcRoleMapping::query()->exists())->toBeFalse();
});

it('tests the connection without signing in', function (): void {
    $this->actingAs($this->admin)->postJson(SSO_PAGE_URL.'/test', ['issuer' => IdentityFakeOidcProvider::ISSUER])
        ->assertOk()
        ->assertJson([
            'ok' => true,
            'issuer' => IdentityFakeOidcProvider::ISSUER,
            'tokenEndpoint' => IdentityFakeOidcProvider::ISSUER.'token',
            'keyCount' => 1,
        ]);

    $this->idp->down = true;

    $this->actingAs($this->admin)->postJson(SSO_PAGE_URL.'/test', [])
        ->assertOk()
        ->assertJson(['ok' => false, 'error' => SSO_PAGE_TEST_FAILED]);
});

it('answers every failed connection test with the same sentence', function (): void {
    Http::fake(['https://garbage.test/*' => Http::response(['unexpected' => true])]);

    $this->actingAs($this->admin)->postJson(SSO_PAGE_URL.'/test', ['issuer' => 'https://garbage.test/'])
        ->assertOk()
        ->assertJson(['ok' => false, 'error' => SSO_PAGE_TEST_FAILED]);
});

it('keeps the group mapping from an admin without the role capability', function (): void {
    $identityOnly = identityOidcConsoleAdmin($this->operator, ['platform.access-admin', 'identity.manage-console-sso']);
    $role = identityOidcRole((string) $this->operator->getKey(), 'Escalation Target');

    $this->actingAs($identityOnly)->put(SSO_PAGE_URL.'/mappings', ['mappings' => [
        ['group' => 'crew', 'roleId' => (string) $role->getKey()],
    ]])->assertForbidden();

    expect(ConsoleOidcRoleMapping::query()->exists())->toBeFalse();

    $this->actingAs($identityOnly)->get(SSO_PAGE_URL)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canEditMappings', false)
            ->where('roles', [])
            ->where('mappings', []));

});

it('treats the connection settings as admin-equivalent: saving them needs role management too', function (): void {
    // Whoever controls the issuer controls which account a sign-in resolves to.
    $identityOnly = identityOidcConsoleAdmin($this->operator, ['platform.access-admin', 'identity.manage-console-sso']);

    $this->actingAs($identityOnly)->put(SSO_PAGE_URL, ssoPageForm(['buttonLabel' => 'Hijack', 'issuer' => 'https://evil.test/']))->assertForbidden();

    expect(ConsoleOidcSetting::query()->exists())->toBeFalse();

    $this->actingAs($identityOnly)->get(SSO_PAGE_URL)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canEditSettings', false));
});

it('logs a refused connection save like any other denial, before validating', function (): void {
    Log::spy();
    $identityOnly = identityOidcConsoleAdmin($this->operator, ['platform.access-admin', 'identity.manage-console-sso']);

    // Invalid on purpose: the 403 must win over the validation answer.
    $this->actingAs($identityOnly)->put(SSO_PAGE_URL, ssoPageForm(['issuer' => 'not a url']))->assertForbidden();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'authorization.denied'
            && ($context['class'] ?? null) === SaveConsoleOidcSettings::class
            && ($context['actor_id'] ?? null) === (string) $identityOnly->getKey())
        ->once();
    expect(AuditLogEntry::query()->where('action', 'authorization.denied')->where('actor_id', $identityOnly->getKey())->exists())->toBeTrue();
});

it('saves the connection settings for an admin who holds both capabilities', function (): void {
    $this->actingAs($this->admin)->put(SSO_PAGE_URL, ssoPageForm(['buttonLabel' => 'Allowed']))->assertSessionHasNoErrors();

    expect(ConsoleOidcSetting::query()->sole()->button_label)->toBe('Allowed');

    $this->actingAs($this->admin)->get(SSO_PAGE_URL)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canEditSettings', true));
});

it('offers the mapping editor to an admin who holds both capabilities', function (): void {
    $this->actingAs($this->admin)->get(SSO_PAGE_URL)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canEditMappings', true));
});

it('never flashes the client secret back into the form after a refused save', function (): void {
    $this->idp->down = true;

    $this->actingAs($this->admin)
        ->put(SSO_PAGE_URL, ssoPageForm(['enabled' => true, 'clientSecret' => 'typed-secret']))
        ->assertSessionHasErrors('enabled')
        ->assertSessionHas('_old_input.enabled')
        ->assertSessionMissing('_old_input.clientSecret');
});
