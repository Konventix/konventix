<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Platform\Events\BrandThemeChoicesReset;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\UserThemeChoice;
use Konventix\Platform\Theming\ThemeSelectionResolver;

/**
 * D-THM-06: a brand's default theme, the catalogue themes it offers, and
 * the reset that sends every member back to the default — audit-logged,
 * own brand only (Review Focus 4).
 */
it('offers catalogue themes and makes one the default', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();
    $retro = themeCompiledCatalogue('Retro 90s');
    $pixel = themeCompiledCatalogue('Pixelart');

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme/settings", [
            'defaultThemeId' => $retro->getKey(),
            'offeredThemeIds' => [$pixel->getKey(), $retro->getKey()],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme");

    $brand->refresh();
    $selection = app(ThemeSelectionResolver::class)->forBrand($brand, null);

    // Derivation: the brand theme comes first, then the stored order.
    expect($brand->offeredThemeIds())->toBe([$pixel->getKey(), $retro->getKey()])
        ->and($brand->default_theme_id)->toBe($retro->getKey())
        ->and(Theme::query()->brandThemeOf((string) $brand->getKey())->exists())->toBeTrue()
        ->and($selection->defaultThemeId)->toBe($retro->getKey())
        ->and(array_map(fn ($option) => $option->name, $selection->options))->toBe([$brand->name, 'Pixelart', 'Retro 90s']);
});

it('makes the brand theme the default when none is named', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();
    $retro = themeCompiledCatalogue('Retro 90s');
    $brand->forceFill(['default_theme_id' => $retro->getKey(), 'offered_theme_ids' => [$retro->getKey()]])->save();

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme/settings", [
            'defaultThemeId' => null,
            'offeredThemeIds' => [],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme");

    $brandThemeId = Theme::query()->brandThemeOf((string) $brand->getKey())->value('id');

    expect($brandThemeId)->not->toBeNull()
        ->and($brand->refresh()->default_theme_id)->toBe($brandThemeId)
        ->and($brand->offeredThemeIds())->toBe([]);
});

it('refuses a default that is neither the brand theme nor offered', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();
    $retro = themeCompiledCatalogue('Retro 90s');

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme/settings", [
            'defaultThemeId' => $retro->getKey(),
            'offeredThemeIds' => [],
        ])
        ->assertSessionHasErrors('defaultThemeId');
});

it('refuses to offer anything but a catalogue theme with a file', function (string $kind): void {
    [, $admin, $brand] = operatorWithThemeAdmin();
    $other = Brand::factory()->create();

    $id = match ($kind) {
        'another brand theme' => (string) themeBrandOffering($other)[0]->getKey(),
        'an uncompiled catalogue theme' => (string) Theme::factory()->create()->getKey(),
        'an unknown id' => (string) Str::ulid(),
    };

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme/settings", [
            'defaultThemeId' => null,
            'offeredThemeIds' => [$id],
        ])
        ->assertSessionHasErrors('offeredThemeIds');
})->with(['another brand theme', 'an uncompiled catalogue theme', 'an unknown id']);

it('resets the brand choices, bumps the generation and audits it, leaving other brands alone', function (): void {
    Event::fake([BrandThemeChoicesReset::class]);

    [, $admin, $brand] = operatorWithThemeAdmin();
    [$own, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    $other = Brand::factory()->create();
    [, [$pixel]] = themeBrandOffering($other, 'Pixelart');

    $member = (string) Str::ulid();
    themeChoiceFor($brand, $member, $retro);
    themeChoiceFor($brand, (string) Str::ulid(), $own);
    themeChoiceFor($other, $member, $pixel);

    $this->actingAs($admin)
        ->post("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme/reset-choices")
        ->assertRedirect("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme");

    // Derivation: two choices on this brand, generation 1 → 2; the other
    // brand's one choice stays.
    expect(UserThemeChoice::withoutBrandScope()->forBrand((string) $brand->getKey())->count())->toBe(0)
        ->and(UserThemeChoice::withoutBrandScope()->forBrand((string) $other->getKey())->count())->toBe(1)
        ->and($brand->refresh()->theme_generation)->toBe(2)
        ->and($other->refresh()->theme_generation)->toBe(1);

    Event::assertDispatched(BrandThemeChoicesReset::class, fn (BrandThemeChoicesReset $event): bool => $event->brandId === $brand->getKey()
        && $event->removedChoices === 2
        && $event->generation === 2
        && $event->actorUserId === (string) $admin->getKey()
        && $event->auditEntry()->action === 'platform.theme-choices.reset');
});

it('hands the editor the settings with the number of stored choices', function (): void {
    [, $admin, $brand] = operatorWithThemeAdmin();
    [$own, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    themeChoiceFor($brand, (string) Str::ulid(), $retro);

    $this->actingAs($admin)
        ->get("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('settings.brandThemeId', $own->getKey())
            ->where('settings.offeredThemeIds', [$retro->getKey()])
            ->where('settings.choiceCount', 1)
            ->where('settings.catalogue.0.name', 'Retro 90s'));
});

it('answers 404 to a brand console user for another brand, and serves their own', function (): void {
    Event::fake([BrandThemeChoicesReset::class]);

    [, , $brand] = operatorWithThemeAdmin();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'theme-settings-other']);
    $user = brandConsoleUser($brand, ['platform.access-admin', 'platform.manage-brand-theme']);

    $this->actingAs($user)
        ->put("http://admin.theme.test/admin/brands/{$other->getKey()}/theme/settings", ['defaultThemeId' => null, 'offeredThemeIds' => []])
        ->assertNotFound();

    $this->actingAs($user)
        ->post("http://admin.theme.test/admin/brands/{$other->getKey()}/theme/reset-choices")
        ->assertNotFound();

    $this->actingAs($user)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme/settings", ['defaultThemeId' => null, 'offeredThemeIds' => []])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    [, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    themeChoiceFor($brand, (string) Str::ulid(), $retro);

    $this->actingAs($user)
        ->post("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme/reset-choices")
        ->assertRedirect("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme");

    expect(UserThemeChoice::withoutBrandScope()->forBrand((string) $brand->getKey())->count())->toBe(0)
        ->and($brand->refresh()->theme_generation)->toBe(2);

    Event::assertDispatched(BrandThemeChoicesReset::class, fn (BrandThemeChoicesReset $event): bool => $event->removedChoices === 1
        && $event->actorUserId === (string) $user->getKey());
});

it('answers 404 to a sibling brand before it validates the payload (#370)', function (): void {
    [, , $brand] = operatorWithThemeAdmin();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'theme-settings-invalid']);
    $user = brandConsoleUser($brand, ['platform.access-admin', 'platform.manage-brand-theme']);

    $this->actingAs($user)
        ->put("http://admin.theme.test/admin/brands/{$other->getKey()}/theme/settings", ['defaultThemeId' => 'not-a-ulid', 'offeredThemeIds' => 'nope'])
        ->assertNotFound();

    $this->actingAs($user)
        ->put("http://admin.theme.test/admin/brands/{$brand->getKey()}/theme/settings", ['defaultThemeId' => 'not-a-ulid', 'offeredThemeIds' => 'nope'])
        ->assertSessionHasErrors();
});
