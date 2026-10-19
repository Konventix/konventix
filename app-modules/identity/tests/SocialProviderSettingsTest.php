<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Enums\SocialAction;
use Konventix\Identity\Enums\SwitchSource;
use Konventix\Identity\Enums\ValueSource;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Identity\Settings\Overrides;
use Konventix\Identity\Social\SocialProviderSettings;
use Konventix\Platform\Models\Brand;

/**
 * #533 (ADR-0082): where a sign-in switch and a provider credential come
 * from. Switch: brand row ?? operator row ?? configuration, and never while
 * the provider's credentials are missing; sign-up never without log-in.
 * Credential: operator row ?? environment. `providerSettings*` helper names
 * are scoped to this file (.ai/rules/tests.md).
 */
function providerSettingsFresh(): SocialProviderSettings
{
    // The request boundary Octane gives: the scoped resolver and its row
    // cache are forgotten, so the next read sees what the test just wrote.
    app()->forgetScopedInstances();

    return app(SocialProviderSettings::class);
}

it('follows the configuration while nobody has saved anything', function (): void {
    $settings = providerSettingsFresh();

    foreach (SocialAction::cases() as $action) {
        expect($settings->allows('steam', $action))->toBeTrue()
            ->and($settings->switchSource('steam', $action))->toBe(SwitchSource::Config);
    }

    config(['identity.social.providers.steam.login' => false]);
    $settings = providerSettingsFresh();

    expect($settings->allows('steam', SocialAction::Login))->toBeFalse()
        ->and($settings->switchValue('steam', SocialAction::Signup))->toBeTrue()
        ->and($settings->allows('steam', SocialAction::Signup))->toBeFalse()
        ->and($settings->allows('steam', SocialAction::Link))->toBeTrue();
});

it('lets the operator row override the configuration, and a null inherit it', function (): void {
    SocialProviderSetting::factory()->create(['provider' => 'steam', 'signup' => false, 'login' => null, 'link' => null]);
    $settings = providerSettingsFresh();

    expect($settings->allows('steam', SocialAction::Signup))->toBeFalse()
        ->and($settings->switchSource('steam', SocialAction::Signup))->toBe(SwitchSource::Operator)
        ->and($settings->operatorValue('steam', SocialAction::Signup))->toBeFalse()
        ->and($settings->allows('steam', SocialAction::Login))->toBeTrue()
        ->and($settings->switchSource('steam', SocialAction::Login))->toBe(SwitchSource::Config)
        ->and($settings->operatorValue('steam', SocialAction::Login))->toBeNull();

    config(['identity.social.providers.steam.link' => false]);
    SocialProviderSetting::query()->update(['link' => true]);

    expect(providerSettingsFresh()->allows('steam', SocialAction::Link))->toBeTrue();
});

it('lets a brand row override the operator for that brand only, and leaves the console on the operator value', function (): void {
    $sxlan = Brand::factory()->create();
    $other = Brand::factory()->create();
    SocialProviderSetting::factory()->create(['provider' => 'steam', 'login' => false]);
    SocialProviderSetting::factory()->forBrand((string) $sxlan->getKey())->create(['provider' => 'steam', 'login' => true]);
    $settings = providerSettingsFresh();

    expect($settings->allows('steam', SocialAction::Login, (string) $sxlan->getKey()))->toBeTrue()
        ->and($settings->switchSource('steam', SocialAction::Login, (string) $sxlan->getKey()))->toBe(SwitchSource::Brand)
        ->and($settings->brandValue((string) $sxlan->getKey(), 'steam', SocialAction::Login))->toBeTrue()
        ->and($settings->allows('steam', SocialAction::Login, (string) $other->getKey()))->toBeFalse()
        ->and($settings->switchSource('steam', SocialAction::Login, (string) $other->getKey()))->toBe(SwitchSource::Operator)
        // The console host resolves no brand: the operator's value applies.
        ->and($settings->allows('steam', SocialAction::Login))->toBeFalse();
});

it('reads a null on the brand row as the operator value', function (): void {
    $brand = Brand::factory()->create();
    SocialProviderSetting::factory()->create(['provider' => 'steam', 'link' => false]);
    SocialProviderSetting::factory()->forBrand((string) $brand->getKey())->create(['provider' => 'steam', 'link' => null, 'signup' => true]);

    expect(providerSettingsFresh()->allows('steam', SocialAction::Link, (string) $brand->getKey()))->toBeFalse();
});

it('never allows sign-up while log-in is off, whatever sign-up says', function (): void {
    $brand = Brand::factory()->create();
    SocialProviderSetting::factory()->forBrand((string) $brand->getKey())->create(['provider' => 'steam', 'signup' => true, 'login' => false]);
    $settings = providerSettingsFresh();

    expect($settings->switchValue('steam', SocialAction::Signup, (string) $brand->getKey()))->toBeTrue()
        ->and($settings->allows('steam', SocialAction::Signup, (string) $brand->getKey()))->toBeFalse();
});

it('takes a credential from the operator row before the environment, never from a blank or a brand row', function (): void {
    config(['services.steam.client_secret' => 'env-steam-key']);

    expect(providerSettingsFresh()->credentials('steam')->apiKey)->toBe('env-steam-key')
        ->and(providerSettingsFresh()->source('steam', 'api_key'))->toBe(ValueSource::Environment);

    $brand = Brand::factory()->create();
    SocialProviderSetting::factory()->forBrand((string) $brand->getKey())->create(['provider' => 'steam', 'api_key' => 'brand-key']);
    $row = SocialProviderSetting::factory()->create(['provider' => 'steam', 'api_key' => '   ']);

    expect(providerSettingsFresh()->credentials('steam')->apiKey)->toBe('env-steam-key');

    $row->forceFill(['api_key' => ' db-steam-key '])->save();

    expect(providerSettingsFresh()->credentials('steam')->apiKey)->toBe('db-steam-key')
        ->and(providerSettingsFresh()->source('steam', 'api_key'))->toBe(ValueSource::Database)
        // Steam has no client id or secret: those fields resolve to nothing.
        ->and(providerSettingsFresh()->credentials('steam')->clientId)->toBeNull()
        ->and(providerSettingsFresh()->source('steam', 'client_secret'))->toBe(ValueSource::None);

    $row->forceFill(['api_key' => null])->save();
    config(['services.steam.client_secret' => null]);

    expect(providerSettingsFresh()->credentials('steam')->apiKey)->toBeNull()
        ->and(providerSettingsFresh()->source('steam', 'api_key'))->toBe(ValueSource::None)
        // Steam needs no credential to be offered: the key only decorates.
        ->and(providerSettingsFresh()->available('steam'))->toBeTrue()
        ->and(providerSettingsFresh()->missingCredentials('steam'))->toBe([]);
});

it('treats an undecryptable credential as not set and never throws', function (): void {
    config(['services.steam.client_secret' => 'env-steam-key', 'services.discord.client_id' => 'env-client', 'services.discord.client_secret' => 'env-secret']);
    SocialProviderSetting::factory()->create(['provider' => 'steam', 'api_key' => 'db-steam-key']);
    SocialProviderSetting::factory()->create(['provider' => 'discord', 'client_id' => 'db-client', 'client_secret' => 'db-secret']);
    // A rotated APP_KEY or a corrupt value: ciphertext the key cannot open.
    DB::table('social_provider_settings')->update(['api_key' => 'garbage-ciphertext', 'client_secret' => 'garbage-ciphertext']);

    $settings = providerSettingsFresh();

    expect($settings->credentials('steam')->apiKey)->toBe('env-steam-key')
        ->and($settings->source('steam', 'api_key'))->toBe(ValueSource::Environment)
        ->and($settings->credentials('discord')->clientSecret)->toBe('env-secret')
        ->and($settings->source('discord', 'client_secret'))->toBe(ValueSource::Environment)
        // The readable plain column still comes from the row.
        ->and($settings->credentials('discord')->clientId)->toBe('db-client')
        ->and($settings->available('discord'))->toBeTrue()
        ->and(fn () => $settings->offered(null))->not->toThrow(Throwable::class);
});

it('stores the credentials encrypted and keeps them out of serialisation', function (): void {
    $row = SocialProviderSetting::factory()->create(['provider' => 'steam', 'api_key' => 'db-steam-key', 'client_secret' => 'never-shown']);

    $raw = DB::table('social_provider_settings')->where('id', $row->getKey())->first();

    expect($raw->api_key)->not->toContain('db-steam-key')
        ->and($raw->client_secret)->not->toContain('never-shown')
        ->and($row->fresh()->api_key)->toBe('db-steam-key')
        ->and(json_encode($row->fresh()->toArray()))->not->toContain('db-steam-key')
        ->and(json_encode($row->fresh()->toArray()))->not->toContain('never-shown');
});

it('reads the table once per request and again after forget()', function (): void {
    SocialProviderSetting::factory()->create(['provider' => 'steam', 'login' => true]);
    $settings = providerSettingsFresh();

    DB::enableQueryLog();
    $settings->allows('steam', SocialAction::Login);
    $settings->allows('steam', SocialAction::Signup, 'brand-that-does-not-exist');
    $settings->credentials('steam');
    $settings->offered(null);
    $reads = fn (): int => collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'social_provider_settings'))->count();

    expect($reads())->toBe(1);

    $settings->forget();
    $settings->allows('steam', SocialAction::Login);

    expect($reads())->toBe(2);
});

it('is a scoped binding: the next request reads what this one saved', function (): void {
    $first = providerSettingsFresh();

    expect($first->allows('steam', SocialAction::Login))->toBeTrue();

    SocialProviderSetting::factory()->create(['provider' => 'steam', 'login' => false]);
    $second = providerSettingsFresh();

    expect($second)->not->toBe($first)
        ->and($second->allows('steam', SocialAction::Login))->toBeFalse();
});

it('offers exactly what a page may render', function (): void {
    expect(array_map(fn ($offer): array => $offer->toArray(), providerSettingsFresh()->offered(null)))->toBe([
        ['provider' => 'steam', 'label' => 'Steam', 'signup' => true, 'login' => true, 'link' => true],
    ]);

    $row = SocialProviderSetting::factory()->create(['provider' => 'steam', 'login' => false]);

    expect(array_map(fn ($offer): array => $offer->toArray(), providerSettingsFresh()->offered(null)))->toBe([
        ['provider' => 'steam', 'label' => 'Steam', 'signup' => false, 'login' => false, 'link' => true],
    ]);

    $row->forceFill(['link' => false])->save();

    expect(providerSettingsFresh()->offered(null))->toBe([]);
});

it('allows one operator row and one row per brand and provider', function (): void {
    SocialProviderSetting::factory()->create(['provider' => 'steam']);

    expect(fn () => SocialProviderSetting::factory()->create(['provider' => 'steam']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('resolves overrides most specific first', function (): void {
    expect(Overrides::flag(true))->toBeTrue()
        ->and(Overrides::flag(true, null, false))->toBeFalse()
        ->and(Overrides::flag(false, true, false))->toBeTrue()
        ->and(Overrides::flag(false, null, null))->toBeFalse()
        ->and(Overrides::text(null, ' env '))->toBe('env')
        ->and(Overrides::text('  ', 'env'))->toBe('env')
        ->and(Overrides::text(' db ', 'env'))->toBe('db')
        ->and(Overrides::text(null, ''))->toBeNull()
        ->and(Overrides::textSource('db', 'env'))->toBe(ValueSource::Database)
        ->and(Overrides::textSource(null, 'env'))->toBe(ValueSource::Environment)
        ->and(Overrides::textSource('', null))->toBe(ValueSource::None);
});
