<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\ChooseTheme;
use Konventix\Platform\Actions\DeleteCatalogueTheme;
use Konventix\Platform\Actions\ResetBrandThemeChoices;
use Konventix\Platform\Gdpr\HubAccessGdprHandler;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\UserThemeChoice;

/**
 * D-THM-07/08: a signed-in member's theme per brand, stored with the
 * generation it was made in and handed to the page head as stored — the
 * picker decides whether it still counts (Review Focus 2, 5).
 */
beforeEach(function (): void {
    Storage::fake('media');
});

it('stores a member choice for this brand with the brand generation, and hands it to the page', function (): void {
    $brand = $this->withBrand();
    [, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    $brand->forceFill(['theme_generation' => 4])->save();
    $member = User::factory()->create();

    $this->actingAs($member)
        ->put('/settings/appearance/theme', ['themeId' => $retro->getKey()])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $choice = UserThemeChoice::withoutBrandScope()->forBrand((string) $brand->getKey())->sole();

    expect($choice->user_id)->toBe((string) $member->getKey())
        ->and($choice->theme_id)->toBe($retro->getKey())
        ->and($choice->generation)->toBe(4);

    $this->actingAs($member)
        ->get(route('home'))
        ->assertInertia(fn ($page) => $page
            ->where('themeSelection.choice.themeId', $retro->getKey())
            ->where('themeSelection.choice.generation', 4))
        // The server renders the chosen file as the head's theme link.
        ->assertSee('<link rel="stylesheet" id="konventix-theme" href="'.$retro->stylesheetUrl().'">', escape: false);
});

it('clears the choice with null, and keeps one choice per member and brand', function (): void {
    $brand = $this->withBrand();
    [$own, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    $member = User::factory()->create();

    $this->actingAs($member)->put('/settings/appearance/theme', ['themeId' => $retro->getKey()]);
    $this->actingAs($member)->put('/settings/appearance/theme', ['themeId' => $own->getKey()]);

    expect(UserThemeChoice::withoutBrandScope()->forBrand((string) $brand->getKey())->pluck('theme_id')->all())->toBe([$own->getKey()]);

    $this->actingAs($member)->put('/settings/appearance/theme', ['themeId' => null])->assertSessionHasNoErrors();

    expect(UserThemeChoice::withoutBrandScope()->forBrand((string) $brand->getKey())->count())->toBe(0);
});

it('refuses a theme the brand does not offer', function (): void {
    $brand = $this->withBrand();
    themeBrandOffering($brand);
    $other = Brand::factory()->create();
    [, [$elsewhere]] = themeBrandOffering($other, 'Halloween');
    $member = User::factory()->create();

    $this->actingAs($member)
        ->put('/settings/appearance/theme', ['themeId' => $elsewhere->getKey()])
        ->assertSessionHasErrors('themeId');

    expect(UserThemeChoice::withoutBrandScope()->count())->toBe(0);
});

it('asks a guest to sign in', function (): void {
    $brand = $this->withBrand();
    [, [$retro]] = themeBrandOffering($brand, 'Retro 90s');

    $this->put('/settings/appearance/theme', ['themeId' => $retro->getKey()])->assertRedirect(route('login'));

    // Guests always see the brand default (D-THM-07).
    $this->get(route('home'))->assertInertia(fn ($page) => $page->where('themeSelection.choice', null));
});

it('hands over a choice the brand stopped offering as stored, and the picker falls back', function (): void {
    $brand = $this->withBrand();
    [$own, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    $member = User::factory()->create();
    themeChoiceFor($brand, (string) $member->getKey(), $retro);

    $brand->forceFill(['offered_theme_ids' => []])->save();

    // Derivation: the choice still names Retro 90s, but no option does —
    // pickThemeStylesheet() and its PHP mirror then take the default
    // (themePicks.json), so the server renders the brand theme's link.
    $this->actingAs($member)
        ->get(route('home'))
        ->assertInertia(fn ($page) => $page
            ->where('themeSelection.choice.themeId', $retro->getKey())
            ->has('themeSelection.options', 1))
        ->assertSee('<link rel="stylesheet" id="konventix-theme" href="'.$own->stylesheetUrl().'">', escape: false)
        ->assertDontSee($retro->stylesheetUrl(), escape: false);
});

it('forgets every choice of the brand on a reset', function (): void {
    $brand = $this->withBrand();
    [, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    $member = User::factory()->create();
    themeChoiceFor($brand, (string) $member->getKey(), $retro);

    app(ResetBrandThemeChoices::class)->handle($brand, null);

    $this->actingAs($member)
        ->get(route('home'))
        ->assertInertia(fn ($page) => $page
            ->where('themeSelection.choice', null)
            ->where('themeSelection.generation', 2));
});

it('drops a choice with its catalogue theme once no brand offers it', function (): void {
    $brand = $this->withBrand();
    [, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    $member = User::factory()->create();
    themeChoiceFor($brand, (string) $member->getKey(), $retro);
    $brand->forceFill(['offered_theme_ids' => []])->save();

    app(DeleteCatalogueTheme::class)->handle($retro);

    expect(UserThemeChoice::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($member)
        ->get(route('home'))
        ->assertInertia(fn ($page) => $page->where('themeSelection.choice', null));
});

it('exports and erases a member choices with their personal data', function (): void {
    $brand = $this->withBrand();
    [, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    $member = User::factory()->create();
    themeChoiceFor($brand, (string) $member->getKey(), $retro, 3);

    $handler = app(HubAccessGdprHandler::class);
    $subject = SubjectRef::forUser((string) $member->getKey());

    expect($handler->exportFor($subject)['theme_choices'])->toHaveCount(1)
        ->and($handler->exportFor($subject)['theme_choices'][0])->toMatchArray([
            'brand_id' => $brand->getKey(),
            'theme_id' => $retro->getKey(),
            'generation' => 3,
        ]);

    $handler->delete($subject, DeletionMode::Anonymize);

    expect(UserThemeChoice::withoutBrandScope()->count())->toBe(0);
});

it('asks an unverified member to verify first (parity with the appearance page)', function (): void {
    $brand = $this->withBrand();
    [, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    $member = User::factory()->unverified()->create();

    $this->actingAs($member)
        ->put('/settings/appearance/theme', ['themeId' => $retro->getKey()])
        ->assertRedirect(route('verification.notice'));

    expect(UserThemeChoice::withoutBrandScope()->count())->toBe(0);
});

it('updates the stored row in place when a choice already exists', function (): void {
    $brand = $this->withBrand();
    [, [$retro, $halloween]] = themeBrandOffering($brand, 'Retro 90s', 'Halloween');
    $brand->forceFill(['theme_generation' => 5])->save();
    $member = User::factory()->create();
    $stored = themeChoiceFor($brand, (string) $member->getKey(), $retro, 1);

    app(ChooseTheme::class)->handle($brand, (string) $member->getKey(), (string) $halloween->getKey());

    $rows = UserThemeChoice::withoutBrandScope()->forBrand((string) $brand->getKey())->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->id)->toBe($stored->id)
        ->and($rows->first()->theme_id)->toBe($halloween->getKey())
        ->and($rows->first()->generation)->toBe(5);
});

it('renders the appearance page with the brand themes to choose from', function (): void {
    $brand = $this->withBrand();
    themeBrandOffering($brand, 'Retro 90s');

    $this->actingAs(User::factory()->create())
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('settings/Appearance')
            ->has('themeSelection.options', 2)
            ->where('themeSelection.options.1.name', 'Retro 90s'));
});

it('keeps a choice on its own brand: another brand sees none, and its own choice is independent', function (): void {
    $brandA = $this->withBrand();
    [, [$retroA]] = themeBrandOffering($brandA, 'Retro 90s');
    $brandB = Brand::factory()->withDomain('other-brand.test')->create();
    [, [$retroB, $halloweenB]] = themeBrandOffering($brandB, 'Retro 90s', 'Halloween');
    $member = User::factory()->create();

    $this->actingAs($member)->put('/settings/appearance/theme', ['themeId' => $retroA->getKey()])->assertSessionHasNoErrors();

    $this->actingAs($member)
        ->get('http://other-brand.test/')
        ->assertInertia(fn ($page) => $page
            ->where('themeSelection.options.1.id', $retroB->getKey())
            ->where('themeSelection.choice', null));

    $this->actingAs($member)
        ->put('http://other-brand.test/settings/appearance/theme', ['themeId' => $halloweenB->getKey()])
        ->assertSessionHasNoErrors();

    $this->actingAs($member)
        ->get('http://other-brand.test/')
        ->assertInertia(fn ($page) => $page->where('themeSelection.choice.themeId', $halloweenB->getKey()));

    $this->actingAs($member)
        ->get('http://localhost/')
        ->assertInertia(fn ($page) => $page->where('themeSelection.choice.themeId', $retroA->getKey()));

    expect(UserThemeChoice::withoutBrandScope()->forBrand((string) $brandA->getKey())->sole()->theme_id)->toBe($retroA->getKey())
        ->and(UserThemeChoice::withoutBrandScope()->forBrand((string) $brandB->getKey())->sole()->theme_id)->toBe($halloweenB->getKey());
});

it('carries the theme selection on a partial reload for another prop', function (): void {
    $brand = $this->withBrand();
    [, [$retro]] = themeBrandOffering($brand, 'Retro 90s');
    $member = User::factory()->create();
    themeChoiceFor($brand, (string) $member->getKey(), $retro, 1);

    $component = null;
    $this->actingAs($member)->get(route('home'))->assertInertia(function ($page) use (&$component): void {
        $component = $page->toArray()['component'];
    });
    $version = Inertia\Inertia::getVersion();

    $this->actingAs($member)
        ->get(route('home'), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => $component,
            'X-Inertia-Partial-Data' => 'errors',
        ])
        ->assertOk()
        ->assertJsonPath('props.themeSelection.choice.themeId', $retro->getKey());
});
