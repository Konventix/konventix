<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Actions\SaveBrandSocialProviderOverrides;
use Konventix\Identity\Actions\SaveSocialProviderSettings;
use Konventix\Identity\Data\SaveBrandSocialProviderOverridesData;
use Konventix\Identity\Enums\SocialAction;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Identity\Social\SocialProviderSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #533: a brand's own switches over the operator's, from the brand edit
 * page. Signed in through the shared `identityConsoleAdmin()` helper (host
 * `admin.console-admin.test`) with the brand-list capability added.
 */
const BRAND_SIGN_IN_PERMISSIONS = ['platform.access-admin', 'platform.view-brands', 'identity.manage-social-providers'];

function brandSignInPayload(?bool $steamLogin = null, ?bool $discordLink = null): array
{
    return ['overrides' => [
        ['provider' => 'steam', 'signup' => null, 'login' => $steamLogin, 'link' => null],
        ['provider' => 'discord', 'signup' => null, 'login' => null, 'link' => $discordLink],
    ]];
}

it('shows the card on the brand page with each provider’s brand value and the operator value it inherits', function (): void {
    [, $admin] = identityConsoleAdmin(BRAND_SIGN_IN_PERMISSIONS);
    $brand = $this->withBrand();
    SocialProviderSetting::factory()->create(['provider' => 'steam', 'link' => false]);
    SocialProviderSetting::factory()->forBrand((string) $brand->getKey())->create(['provider' => 'steam', 'login' => false]);

    $this->actingAs($admin)->get('http://admin.console-admin.test/admin/brands/'.$brand->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/brands/Edit')
            ->where('settingsCards', fn ($cards): bool => ($card = collect($cards)->firstWhere('component', 'identity/admin/SocialProviderBrandCard')) !== null
                && $card['props']['brandId'] === (string) $brand->getKey()
                && $card['props']['providers'][0]['provider'] === 'steam'
                && $card['props']['providers'][0]['switches'][1] === ['action' => 'login', 'stored' => false, 'inherited' => true, 'effective' => false, 'source' => 'brand']
                && $card['props']['providers'][0]['switches'][2] === ['action' => 'link', 'stored' => null, 'inherited' => false, 'effective' => false, 'source' => 'operator']
                && $card['props']['providers'][1]['provider'] === 'discord'
                && $card['props']['providers'][1]['available'] === false));
});

it('leaves the card off the brand page without the capability', function (): void {
    [, $admin] = identityConsoleAdmin(['platform.access-admin', 'platform.view-brands']);
    $brand = $this->withBrand();

    $this->actingAs($admin)->get('http://admin.console-admin.test/admin/brands/'.$brand->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('settingsCards', fn ($cards): bool => collect($cards)->firstWhere('component', 'identity/admin/SocialProviderBrandCard') === null));
});

it('saves the overrides, drops a row that inherits everything, and audits per provider', function (): void {
    [, $admin] = identityConsoleAdmin(BRAND_SIGN_IN_PERMISSIONS);
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();

    $this->actingAs($admin)
        ->put('http://admin.console-admin.test/admin/brands/'.$brandId.'/sign-in', brandSignInPayload(steamLogin: false, discordLink: true))
        ->assertRedirect();

    $settings = tap(app(SocialProviderSettings::class))->forget();
    expect($settings->brandValue($brandId, 'steam', SocialAction::Login))->toBeFalse()
        ->and($settings->brandValue($brandId, 'discord', SocialAction::Link))->toBeTrue()
        ->and($settings->allows('steam', SocialAction::Login, $brandId))->toBeFalse()
        ->and($settings->allows('steam', SocialAction::Login))->toBeTrue();

    $entries = AuditLogEntry::query()->where('action', SaveSocialProviderSettings::AUDIT_ACTION)->get();
    expect($entries)->toHaveCount(2)
        ->and($entries->every(fn (AuditLogEntry $entry): bool => $entry->brand_id === $brandId && $entry->subject_id === $brandId))->toBeTrue()
        ->and($entries->firstWhere('context.provider', 'steam')->context)->toEqual(['provider' => 'steam', 'scope' => 'brand', 'login' => 'inherit→off'])
        ->and($entries->firstWhere('context.provider', 'discord')->context)->toEqual(['provider' => 'discord', 'scope' => 'brand', 'link' => 'inherit→on']);

    $this->actingAs($admin)
        ->put('http://admin.console-admin.test/admin/brands/'.$brandId.'/sign-in', brandSignInPayload())
        ->assertRedirect();

    expect(SocialProviderSetting::query()->where('brand_id', $brandId)->count())->toBe(0);
});

it('refuses an unknown provider and a non-boolean switch', function (): void {
    [, $admin] = identityConsoleAdmin(BRAND_SIGN_IN_PERMISSIONS);
    $brand = $this->withBrand();

    $this->actingAs($admin)
        ->put('http://admin.console-admin.test/admin/brands/'.$brand->getKey().'/sign-in', ['overrides' => [
            ['provider' => 'google', 'signup' => null, 'login' => true, 'link' => null],
            ['provider' => 'steam', 'signup' => null, 'login' => 'maybe', 'link' => null],
        ]])
        ->assertSessionHasErrors(['overrides.0.provider', 'overrides.1.login']);

    expect(SocialProviderSetting::query()->count())->toBe(0);
});

it('refuses a brand admin with 403 and a brand of another operator with 404', function (): void {
    $brand = $this->withBrand();
    $brandAdmin = brandConsoleUser($brand, ['platform.access-admin', 'platform.view-brands']);
    identityConsoleAdmin(BRAND_SIGN_IN_PERMISSIONS);

    $this->actingAs($brandAdmin)
        ->put('http://admin.console-admin.test/admin/brands/'.$brand->getKey().'/sign-in', brandSignInPayload(steamLogin: false))
        ->assertForbidden();

    [, $admin] = identityConsoleAdmin(BRAND_SIGN_IN_PERMISSIONS);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'foreign-signin']);

    $this->actingAs($admin)
        ->put('http://admin.console-admin.test/admin/brands/'.$foreign->getKey().'/sign-in', brandSignInPayload(steamLogin: false))
        ->assertNotFound();

    expect(SocialProviderSetting::query()->count())->toBe(0);
});

it('lets the system actor save through the dispatcher', function (): void {
    $brand = $this->withBrand();

    app(ActionDispatcher::class)->as(Actor::system('brand-signin-test'))->dispatch(
        SaveBrandSocialProviderOverrides::class,
        $brand,
        SaveBrandSocialProviderOverridesData::from(brandSignInPayload(steamLogin: true)),
    );

    expect(SocialProviderSetting::query()->where('brand_id', (string) $brand->getKey())->sole()->login)->toBeTrue();
});
