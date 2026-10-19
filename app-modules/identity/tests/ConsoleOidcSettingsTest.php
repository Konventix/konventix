<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Identity\ConsoleSso\ConsoleOidcSettings;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\ConsoleOidcSetting;

/**
 * #534 (ADR-0083): where each console sign-in value comes from. A non-null
 * console value wins over configuration; null and "" inherit; the
 * break-glass list is configuration only. `consoleOidcSettingsFresh()`
 * simulates a new request (Octane forgets scoped instances between them).
 */
function consoleOidcSettingsFresh(): ConsoleOidcSettings
{
    app()->forgetScopedInstances();

    return app(ConsoleOidcSettings::class);
}

beforeEach(function (): void {
    config(['identity.console_oidc' => [
        'enabled' => false,
        'enforce' => false,
        'issuer' => 'https://idp.example.test/realms/staff',
        'client_id' => 'from-env',
        'client_secret' => 'env-secret',
        'scopes' => 'openid profile email groups',
        'button_label' => 'Single Sign-On',
        'groups_claim' => 'groups',
        'break_glass_emails' => '',
    ]]);
});

it('answers from configuration while the console has saved nothing', function (): void {
    $settings = consoleOidcSettingsFresh();

    expect($settings->enabled())->toBeFalse()
        ->and($settings->enforce())->toBeFalse()
        ->and($settings->ssoOnly())->toBeFalse()
        ->and($settings->issuer())->toBe('https://idp.example.test/realms/staff')
        ->and($settings->clientId())->toBe('from-env')
        ->and($settings->clientSecret())->toBe('env-secret')
        ->and($settings->scopes())->toBe(['openid', 'profile', 'email', 'groups'])
        ->and($settings->buttonLabel())->toBe('Single Sign-On')
        ->and($settings->groupsClaim())->toBe('groups')
        ->and($settings->configured())->toBeTrue()
        ->and($settings->source('issuer'))->toBe(ConsoleOidcSettings::SOURCE_ENVIRONMENT)
        ->and($settings->source('enabled'))->toBe(ConsoleOidcSettings::SOURCE_ENVIRONMENT);
});

it('lets a non-null console value win and a null one inherit', function (): void {
    ConsoleOidcSetting::factory()->create([
        'enabled' => true,
        'issuer' => 'https://login.example.test/',
        'client_id' => null,
        'button_label' => 'Staff login',
    ]);

    $settings = consoleOidcSettingsFresh();

    expect($settings->enabled())->toBeTrue()
        ->and($settings->enforce())->toBeFalse()
        ->and($settings->issuer())->toBe('https://login.example.test/')
        ->and($settings->clientId())->toBe('from-env')
        ->and($settings->buttonLabel())->toBe('Staff login')
        ->and($settings->source('issuer'))->toBe(ConsoleOidcSettings::SOURCE_DATABASE)
        ->and($settings->source('client_id'))->toBe(ConsoleOidcSettings::SOURCE_ENVIRONMENT);
});

it('lets a console "off" override a configured "on"', function (): void {
    config(['identity.console_oidc.enabled' => true, 'identity.console_oidc.enforce' => true]);
    ConsoleOidcSetting::factory()->create(['enforce' => false]);

    $settings = consoleOidcSettingsFresh();

    expect($settings->enabled())->toBeTrue()
        ->and($settings->enforce())->toBeFalse()
        ->and($settings->ssoOnly())->toBeFalse()
        ->and($settings->configurationFlag('enforce'))->toBeTrue();
});

it('is SSO only while it is also enabled', function (): void {
    config(['identity.console_oidc.enforce' => true]);
    expect(consoleOidcSettingsFresh()->ssoOnly())->toBeFalse();

    config(['identity.console_oidc.enabled' => true]);
    expect(consoleOidcSettingsFresh()->ssoOnly())->toBeTrue();
});

it('stores the client secret encrypted, says whether one is set and never serialises it', function (): void {
    $row = ConsoleOidcSetting::factory()->create(['client_secret' => 'db-secret']);

    $raw = DB::table('console_oidc_settings')->where('id', $row->getKey())->value('client_secret');
    $settings = consoleOidcSettingsFresh();

    expect($raw)->not->toContain('db-secret')
        ->and($settings->clientSecret())->toBe('db-secret')
        ->and($settings->hasClientSecret())->toBeTrue()
        ->and($settings->source('client_secret'))->toBe(ConsoleOidcSettings::SOURCE_DATABASE)
        ->and($row->toArray())->not->toHaveKey('client_secret');
});

it('is not configured without a secret anywhere', function (): void {
    config(['identity.console_oidc.client_secret' => null]);
    $settings = consoleOidcSettingsFresh();

    expect($settings->hasClientSecret())->toBeFalse()
        ->and($settings->configured())->toBeFalse()
        ->and($settings->source('client_secret'))->toBe(ConsoleOidcSettings::SOURCE_NONE);
});

it('always asks for the openid scope, whatever the separators', function (): void {
    ConsoleOidcSetting::factory()->create(['scopes' => 'profile, email  groups']);

    expect(consoleOidcSettingsFresh()->scopes())->toBe(['openid', 'profile', 'email', 'groups']);
});

it('reads the break-glass list from configuration only, trimmed and case-insensitive', function (): void {
    config(['identity.console_oidc.break_glass_emails' => ' Admin@Example.test ,ops@example.test,,ADMIN@example.test']);
    $settings = consoleOidcSettingsFresh();

    expect($settings->breakGlassEmails())->toBe(['admin@example.test', 'ops@example.test'])
        ->and($settings->isBreakGlass(' admin@EXAMPLE.test '))->toBeTrue()
        ->and($settings->isBreakGlass('someone@example.test'))->toBeFalse()
        ->and($settings->isBreakGlass(null))->toBeFalse();
});

it('accepts the break-glass list as an array too', function (): void {
    config(['identity.console_oidc.break_glass_emails' => ['Rescue@example.test', '']]);

    expect(consoleOidcSettingsFresh()->breakGlassEmails())->toBe(['rescue@example.test']);
});

it('reads a console change on the next request, not in the middle of one', function (): void {
    $settings = consoleOidcSettingsFresh();
    expect($settings->enabled())->toBeFalse();

    ConsoleOidcSetting::factory()->create(['enabled' => true]);

    expect($settings->enabled())->toBeFalse()
        ->and(consoleOidcSettingsFresh()->enabled())->toBeTrue();
});

it('declares the console sign-in capability as operator-only', function (): void {
    expect(Permission::ManageConsoleSso->value)->toBe('identity.manage-console-sso')
        ->and(Permission::operatorOnly())->toContain(Permission::ManageConsoleSso);
});

it('treats a stored client secret that cannot be decrypted as unset', function (): void {
    $row = ConsoleOidcSetting::factory()->create(['client_secret' => 'db-secret']);
    DB::table('console_oidc_settings')->where('id', $row->getKey())->update(['client_secret' => 'not-a-valid-payload']);
    config(['identity.console_oidc.client_secret' => null]);

    $settings = consoleOidcSettingsFresh();

    expect($settings->clientSecret())->toBeNull()
        ->and($settings->hasClientSecret())->toBeFalse()
        ->and($settings->configured())->toBeFalse()
        ->and($settings->source('client_secret'))->toBe(ConsoleOidcSettings::SOURCE_NONE);
});
