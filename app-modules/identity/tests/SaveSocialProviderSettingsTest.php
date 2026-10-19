<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Actions\SaveSocialProviderSettings;
use Konventix\Identity\Data\SaveSocialProviderSettingsData;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Enums\SocialAction;
use Konventix\Identity\Enums\ValueSource;
use Konventix\Identity\Models\Passkey;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\SocialProviderSettingsQuery;
use Konventix\Identity\Social\ProviderOnlyAccounts;
use Konventix\Identity\Social\SocialProviderSettings;
use Konventix\Identity\Social\UnknownSocialProvider;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;

/**
 * #533: the operator row's switches and credentials, written by an ADR-0015
 * Action with one audit entry per save and never a value in it.
 * `saveSocialSystem` is scoped to this file; the console-admin helpers live
 * in Helpers.php.
 */
function saveSocialSystem(string $provider, array $input): SocialProviderSetting
{
    return app(ActionDispatcher::class)
        ->as(Actor::system('save-social-test'))
        ->dispatch(SaveSocialProviderSettings::class, $provider, SaveSocialProviderSettingsData::from($input));
}

it('saves the switches and the provider credentials on the operator row', function (): void {
    $row = saveSocialSystem('discord', [
        'signup' => false,
        'login' => true,
        'link' => null,
        'clientId' => ' discord-db-client ',
        'clientSecret' => 'discord-db-secret',
    ]);

    expect($row->brand_id)->toBeNull()
        ->and($row->provider)->toBe('discord')
        ->and($row->signup)->toBeFalse()
        ->and($row->login)->toBeTrue()
        ->and($row->link)->toBeNull()
        ->and($row->client_id)->toBe('discord-db-client')
        ->and($row->client_secret)->toBe('discord-db-secret')
        ->and(SocialProviderSetting::query()->count())->toBe(1);

    // The same request already reads the new values.
    $settings = app(SocialProviderSettings::class);
    expect($settings->credentials('discord')->clientId)->toBe('discord-db-client')
        ->and($settings->operatorValue('discord', SocialAction::Login))->toBeTrue();
});

it('keeps a stored credential when its field comes back blank, and falls back to the environment on Remove', function (): void {
    config(['services.discord.client_secret' => 'discord-env-secret']);
    saveSocialSystem('discord', ['clientId' => 'discord-db-client', 'clientSecret' => 'discord-db-secret']);

    saveSocialSystem('discord', ['login' => true, 'clientId' => '', 'clientSecret' => '   ']);

    $row = SocialProviderSetting::query()->sole();
    expect($row->client_id)->toBe('discord-db-client')
        ->and($row->client_secret)->toBe('discord-db-secret');

    saveSocialSystem('discord', ['login' => true, 'clearClientSecret' => true]);

    $settings = app(SocialProviderSettings::class);
    expect(SocialProviderSetting::query()->sole()->client_secret)->toBeNull()
        ->and($settings->credentials('discord')->clientSecret)->toBe('discord-env-secret')
        ->and($settings->source('discord', 'client_secret'))->toBe(ValueSource::Environment)
        ->and($settings->source('discord', 'client_id'))->toBe(ValueSource::Database);
});

it('ignores credential fields the provider does not take', function (): void {
    saveSocialSystem('steam', ['clientId' => 'nonsense', 'clientSecret' => 'nonsense', 'apiKey' => 'steam-db-key']);

    $row = SocialProviderSetting::query()->sole();
    expect($row->client_id)->toBeNull()
        ->and($row->client_secret)->toBeNull()
        ->and($row->api_key)->toBe('steam-db-key');
});

it('writes one audit entry per save, naming changes but never a value', function (): void {
    saveSocialSystem('discord', ['login' => true, 'clientId' => 'discord-db-client', 'clientSecret' => 'discord-db-secret']);
    saveSocialSystem('discord', ['login' => true]);
    saveSocialSystem('discord', ['login' => false, 'signup' => false, 'clearClientSecret' => true]);

    $entries = AuditLogEntry::query()->where('action', 'identity.social-provider-settings.saved')->orderBy('occurred_at')->orderBy('id')->get();

    expect($entries)->toHaveCount(3)
        ->and($entries[0]->subject_id)->toBe(SocialProviderSetting::query()->sole()->getKey())
        ->and($entries[0]->actor_type)->toBe('system')
        ->and($entries[0]->context)->toEqual([
            'provider' => 'discord',
            'scope' => 'operator',
            'login' => 'inherit→on',
            'client_id_changed' => true,
            'client_secret_changed' => true,
        ])
        ->and($entries[1]->context)->toEqual([
            'provider' => 'discord',
            'scope' => 'operator',
            'client_id_changed' => false,
            'client_secret_changed' => false,
        ])
        ->and($entries[2]->context)->toEqual([
            'provider' => 'discord',
            'scope' => 'operator',
            'signup' => 'inherit→off',
            'login' => 'on→off',
            'client_id_changed' => false,
            'client_secret_changed' => true,
        ]);

    $everything = json_encode(DB::table('audit_log_entries')->get());
    expect($everything)->not->toContain('discord-db-secret')
        ->and($everything)->not->toContain('discord-db-client');
});

it('refuses a provider nobody registered', function (): void {
    saveSocialSystem('google', ['login' => true]);
})->throws(UnknownSocialProvider::class);

it('refuses a person without the capability, audited, and writes nothing', function (): void {
    [$operator, $admin] = identityConsoleAdmin(['platform.access-admin']);
    identityConsoleSignIn($operator, $admin);

    expect(fn () => app(ActionDispatcher::class)->dispatch(SaveSocialProviderSettings::class, 'steam', SaveSocialProviderSettingsData::from(['login' => false])))
        ->toThrow(AuthorizationDenied::class);

    expect(SocialProviderSetting::query()->count())->toBe(0)
        ->and(DB::table('audit_log_entries')->where('action', 'authorization.denied')->where('actor_id', (string) $admin->getKey())->count())->toBe(1);
});

it('refuses a person holding the capability while no console scope is resolved', function (): void {
    [$operator, $admin] = identityConsoleAdmin();
    identityConsoleSignIn($operator, $admin, resolveScope: false);

    expect(fn () => app(ActionDispatcher::class)->dispatch(SaveSocialProviderSettings::class, 'steam', SaveSocialProviderSettingsData::from(['login' => false])))
        ->toThrow(AuthorizationDenied::class);
});

it('lets an operator user with the capability save, and names them in the audit entry', function (): void {
    [$operator, $admin] = identityConsoleAdmin();
    identityConsoleSignIn($operator, $admin);

    app(ActionDispatcher::class)->dispatch(SaveSocialProviderSettings::class, 'steam', SaveSocialProviderSettingsData::from(['login' => false]));

    expect(SocialProviderSetting::query()->sole()->login)->toBeFalse()
        ->and(AuditLogEntry::query()->where('action', 'identity.social-provider-settings.saved')->sole()->actor_user_id)->toBe($admin->getKey());
});

it('gates the settings read on the same capability', function (): void {
    [$operator, $admin] = identityConsoleAdmin(['platform.access-admin']);
    identityConsoleSignIn($operator, $admin);

    expect(fn () => app(ActionDispatcher::class)->query(SocialProviderSettingsQuery::class))->toThrow(AuthorizationDenied::class);

    [$operator, $allowed] = identityConsoleAdmin(['platform.access-admin', 'identity.manage-social-providers']);
    identityConsoleSignIn($operator, $allowed);

    expect(app(ActionDispatcher::class)->query(SocialProviderSettingsQuery::class)->count())->toBe(0);
});

it('counts the active accounts whose only way in is the provider', function (): void {
    $only = User::factory()->create(['password' => null]);
    SocialIdentity::factory()->for($only)->create(['provider' => 'steam']);

    $withPassword = User::factory()->create();
    SocialIdentity::factory()->for($withPassword)->create(['provider' => 'steam']);

    $withPasskey = User::factory()->create(['password' => null]);
    SocialIdentity::factory()->for($withPasskey)->create(['provider' => 'steam']);
    Passkey::factory()->create(['user_id' => $withPasskey->getKey()]);

    $withDiscordToo = User::factory()->create(['password' => null]);
    SocialIdentity::factory()->for($withDiscordToo)->create(['provider' => 'steam']);
    SocialIdentity::factory()->for($withDiscordToo)->create(['provider' => 'discord', 'provider_user_id' => '80351110224678930']);

    $locked = User::factory()->create(['password' => null, 'state' => AccountState::Locked]);
    SocialIdentity::factory()->for($locked)->create(['provider' => 'steam']);

    $discordOnly = User::factory()->create(['password' => null]);
    SocialIdentity::factory()->for($discordOnly)->create(['provider' => 'discord', 'provider_user_id' => '80351110224678931']);

    $count = app(ProviderOnlyAccounts::class);

    expect($count->count('steam'))->toBe(1)
        ->and($count->count('discord'))->toBe(1);
});

it('saves over a stored credential that no longer decrypts', function (): void {
    saveSocialSystem('discord', ['clientId' => 'discord-id', 'clientSecret' => 'discord-old-secret']);
    DB::table('social_provider_settings')->where('provider', 'discord')->update(['client_secret' => 'not-a-valid-ciphertext']);

    $row = saveSocialSystem('discord', ['clientSecret' => 'discord-new-secret']);
    expect($row->fresh()->client_secret)->toBe('discord-new-secret');

    DB::table('social_provider_settings')->where('provider', 'discord')->update(['client_secret' => 'not-a-valid-ciphertext']);

    $row = saveSocialSystem('discord', ['login' => true]);
    expect($row->fresh()->login)->toBeTrue()
        ->and(DB::table('social_provider_settings')->where('provider', 'discord')->value('client_secret'))->toBeNull();
});
