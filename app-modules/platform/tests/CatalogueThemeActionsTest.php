<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\CreateCatalogueTheme;
use Konventix\Platform\Actions\DeleteCatalogueTheme;
use Konventix\Platform\Actions\DuplicateTheme;
use Konventix\Platform\Actions\EnsureBrandTheme;
use Konventix\Platform\Actions\ExportTheme;
use Konventix\Platform\Actions\UpdateCatalogueTheme;
use Konventix\Platform\Data\CatalogueThemeData;
use Konventix\Platform\Data\CatalogueThemeRowData;
use Konventix\Platform\Data\ImportBrandThemeData;
use Konventix\Platform\Data\ThemeSummaryData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ThemeUsage;

/**
 * The operator's catalogue (D-THM-04, spec §4): validated and compiled like
 * a brand theme, duplicated freely, and never deleted from under a brand
 * that offers it or wears it by default (Review Focus 5).
 */
function catalogueThemeInput(string $name = 'Retro 90s', array $tokens = ['accent' => 'hsl(240 100% 25%)', 'on-accent' => 'hsl(0 0% 100%)']): CatalogueThemeData
{
    return CatalogueThemeData::validateAndCreate(['name' => $name, 'tokens' => $tokens, 'darkTokens' => []]);
}

it('creates a catalogue theme, validated and compiled', function (): void {
    $theme = app(CreateCatalogueTheme::class)->handle(catalogueThemeInput(), 'user-ulid-0000000000000000');

    expect($theme->scope)->toBe(Theme::SCOPE_CATALOGUE)
        ->and($theme->brand_id)->toBeNull()
        ->and($theme->name)->toBe('Retro 90s')
        ->and($theme->created_by_user_id)->toBe('user-ulid-0000000000000000')
        ->and($theme->document->tokens)->toBe(['accent' => 'hsl(240 100% 25%)', 'on-accent' => 'hsl(0 0% 100%)'])
        ->and($theme->refresh()->css)->toContain('--accent:hsl(240 100% 25%)');
});

it('refuses a catalogue theme the contrast rule refuses, and stores nothing', function (): void {
    expect(fn () => app(CreateCatalogueTheme::class)->handle(catalogueThemeInput(tokens: ['text' => '#ffffff', 'surface' => '#ffffff']), null))
        ->toThrow(ValidationException::class);

    expect(Theme::query()->count())->toBe(0);
});

it('updates a catalogue theme and refuses to treat a brand theme as one', function (): void {
    $theme = app(CreateCatalogueTheme::class)->handle(catalogueThemeInput(), null);
    $before = $theme->css_hash;

    $updated = app(UpdateCatalogueTheme::class)->handle($theme, catalogueThemeInput('Retro 95', ['accent' => 'hsl(240 100% 30%)', 'on-accent' => 'hsl(0 0% 100%)']));

    expect($updated->name)->toBe('Retro 95')
        ->and($updated->css_hash)->not->toBe($before)
        ->and($updated->refresh()->css)->toContain('--accent:hsl(240 100% 30%)');

    $brandTheme = app(EnsureBrandTheme::class)->handle(Brand::factory()->create());

    expect(fn () => app(UpdateCatalogueTheme::class)->handle($brandTheme, catalogueThemeInput()))->toThrow(LogicException::class);
});

it('duplicates any theme into the catalogue', function (): void {
    $brand = Brand::factory()->create(['name' => 'SXLan']);
    $brandTheme = app(EnsureBrandTheme::class)->handle($brand);

    $copy = app(DuplicateTheme::class)->handle($brandTheme, null);

    expect($copy->scope)->toBe(Theme::SCOPE_CATALOGUE)
        ->and($copy->name)->toBe('Copy of SXLan')
        ->and($copy->document->toArray())->toEqual($brandTheme->document->toArray())
        ->and($copy->refresh()->css)->toBe($brandTheme->refresh()->css);
});

it('refuses to delete a theme a brand offers or defaults to, and deletes an unused one with its stylesheet', function (): void {
    $offered = app(CreateCatalogueTheme::class)->handle(catalogueThemeInput('Offered'), null);
    $default = app(CreateCatalogueTheme::class)->handle(catalogueThemeInput('Default'), null);
    $unused = app(CreateCatalogueTheme::class)->handle(catalogueThemeInput('Unused'), null);

    $brand = Brand::factory()->create();
    $brand->forceFill(['offered_theme_ids' => [$offered->getKey(), $default->getKey()], 'default_theme_id' => $default->getKey()])->save();

    foreach ([$offered, $default] as $theme) {
        expect(fn () => app(DeleteCatalogueTheme::class)->handle($theme))
            ->toThrow(function (ValidationException $exception): void {
                expect(array_keys($exception->errors()))->toBe(['theme']);
            });
    }

    app(DeleteCatalogueTheme::class)->handle($unused);

    expect(Theme::query()->catalogue()->pluck('name')->sort()->values()->all())->toBe(['Default', 'Offered'])
        ->and(Theme::query()->whereKey($unused->getKey())->exists())->toBeFalse();
});

it('exports a catalogue theme as v3 with its name', function (): void {
    $theme = app(CreateCatalogueTheme::class)->handle(catalogueThemeInput(), null);

    $document = json_decode(app(ExportTheme::class)->handle($theme), true, 512, JSON_THROW_ON_ERROR);

    expect($document['format'])->toBe('konventix.brand-theme/v3')
        ->and($document['name'])->toBe('Retro 90s')
        ->and($document['brand'])->toBeNull()
        ->and($document['overrides'])->toBe(['accent', 'on-accent']);
});

it('caps a duplicate name at 80 characters', function (): void {
    $theme = app(CreateCatalogueTheme::class)->handle(catalogueThemeInput(str_repeat('n', 80)), null);

    expect(mb_strlen(app(DuplicateTheme::class)->handle($theme, null)->name))->toBe(80);

    // Derivation: "Copy of " is 8 characters, so a 71-character name plus a
    // space and one more letter puts the space at position 80 once cut.
    $spaced = app(CreateCatalogueTheme::class)->handle(catalogueThemeInput(str_repeat('n', 71).' x'), null);

    expect(app(DuplicateTheme::class)->handle($spaced, null)->name)->toBe('Copy of '.str_repeat('n', 71));
});

it('round-trips a catalogue theme with shape and dark tokens through export and import', function (): void {
    $hard = ['radius' => 0, 'borderWidth' => 2, 'borderStyle' => 'solid', 'shadow' => 'hard', 'shadowX' => 2, 'shadowY' => 2, 'shadowColor' => 'text'];
    $original = app(CreateCatalogueTheme::class)->handle(CatalogueThemeData::validateAndCreate([
        'name' => 'Round trip',
        'tokens' => ['accent' => 'hsl(240 100% 25%)', 'on-accent' => 'hsl(0 0% 100%)'],
        'darkTokens' => ['accent' => 'hsl(240 100% 75%)', 'on-accent' => 'hsl(0 0% 5%)'],
        'shape' => ['controls' => $hard, 'surfaces' => $hard, 'overlays' => $hard],
        'fonts' => ['heading' => null, 'body' => null],
    ]), null);

    $file = json_decode(app(ExportTheme::class)->handle($original), true, 512, JSON_THROW_ON_ERROR);
    $data = ImportBrandThemeData::validateAndCreate($file)->toCatalogueThemeData('fallback.json');
    $copy = app(CreateCatalogueTheme::class)->handle($data, null);

    expect($copy->getKey())->not->toBe($original->getKey())
        ->and($copy->name)->toBe('Round trip')
        ->and($copy->document->toArray())->toBe($original->document->toArray())
        ->and($copy->document->darkTokens)->not->toBe([])
        ->and($copy->document->shape->controls->shadow)->toBe('hard');
});

it('counts brands that offer or default to a theme, and lists rows with those counts', function (): void {
    $theme = app(CreateCatalogueTheme::class)->handle(catalogueThemeInput(), null);
    $id = (string) $theme->getKey();

    Brand::factory()->create()->forceFill(['offered_theme_ids' => [$id], 'default_theme_id' => $id])->save();
    Brand::factory()->create()->forceFill(['offered_theme_ids' => [$id]])->save();
    Brand::factory()->create();

    $usage = app(ThemeUsage::class);

    // Two brands offer it, one of those also defaults to it: referencing counts that brand once.
    expect($usage->brandsOffering($id))->toBe(2)
        ->and($usage->brandsDefaultingTo($id))->toBe(1)
        ->and($usage->brandsReferencing($id))->toBe(2);

    $rows = CatalogueThemeRowData::ofThemes([$theme], $usage);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->offeredBy)->toBe(2)
        ->and($rows[0]->defaultFor)->toBe(1)
        ->and(ThemeSummaryData::ofTheme($theme)->kind)->toBe(Theme::SCOPE_CATALOGUE);
});

it('turns an imported file into catalogue data, named by the file or the fallback', function (): void {
    $file = ['format' => 'konventix.brand-theme/v3', 'tokens' => ['accent' => 'hsl(240 100% 25%)', 'on-accent' => 'hsl(0 0% 100%)'], 'overrides' => ['accent']];

    $named = ImportBrandThemeData::validateAndCreate($file + ['name' => 'From file'])->toCatalogueThemeData('theme.json');
    $fallback = ImportBrandThemeData::validateAndCreate($file)->toCatalogueThemeData('theme.json');

    expect($named->name)->toBe('From file')
        ->and($fallback->name)->toBe('theme.json')
        // Only the marked override is kept.
        ->and($fallback->tokens)->toBe(['accent' => 'hsl(240 100% 25%)']);
});
