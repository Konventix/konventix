<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Data\ThemeFontsData;
use Konventix\Platform\Data\ThemeShapeData;
use Konventix\Platform\Data\ThemeShapeGroupData;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Theming\ThemeDocumentValidator;

/**
 * D-THM-05: a theme is refused, not warned about, when a shape value leaves
 * its range or a font is not on the font list. The colour rules moved here
 * unchanged from UpdateBrandTheme; ThemeAdminTest and BrandDarkThemeTest
 * keep covering them through the editor.
 */
function themeValidatorDocumentWith(string $group, string $field, int|string $value): ThemeDocumentData
{
    $shape = ThemeShapeData::defaults();
    $values = $shape->group($group)->toArray();
    $values[$field] = $value;
    $shape->{$group} = ThemeShapeGroupData::from($values);

    return ThemeDocumentData::ofParts([], [], $shape, null);
}

it('accepts the platform defaults', function (): void {
    expect(fn () => app(ThemeDocumentValidator::class)->validate(ThemeDocumentData::defaults()))
        ->not->toThrow(ValidationException::class);
});

it('refuses an out-of-range shape value under its own field', function (string $group, string $field, int|string $value): void {
    expect(fn () => app(ThemeDocumentValidator::class)->validate(themeValidatorDocumentWith($group, $field, $value)))
        ->toThrow(function (ValidationException $exception) use ($group, $field): void {
            expect(array_keys($exception->errors()))->toBe(["shape.{$group}.{$field}"]);
        });
})->with([
    // Derivation: ShapeCatalog — radius 0..24, border 0..4, offsets -8..8.
    'radius above 24' => ['controls', 'radius', 25],
    'negative radius' => ['controls', 'radius', -1],
    'border above 4' => ['surfaces', 'borderWidth', 5],
    'unknown border style' => ['overlays', 'borderStyle', 'dotted'],
    'unknown shadow' => ['controls', 'shadow', 'glow'],
    'offset right above 8' => ['surfaces', 'shadowX', 9],
    'offset down below -8' => ['overlays', 'shadowY', -9],
    'shadow colour that is no token' => ['controls', 'shadowColor', 'not-a-token'],
]);

it('accepts every edge of the ranges', function (): void {
    $validator = app(ThemeDocumentValidator::class);

    foreach ([['controls', 'radius', 0], ['controls', 'radius', 24], ['surfaces', 'borderWidth', 0], ['surfaces', 'borderWidth', 4], ['overlays', 'shadowX', -8], ['overlays', 'shadowY', 8]] as [$group, $field, $value]) {
        expect(fn () => $validator->validate(themeValidatorDocumentWith($group, $field, $value)))
            ->not->toThrow(ValidationException::class);
    }
});

it('refuses a font family that is not on the font list and accepts one that is', function (): void {
    $validator = app(ThemeDocumentValidator::class);

    expect(fn () => $validator->validate(ThemeDocumentData::ofParts([], [], null, new ThemeFontsData(heading: 'VT323'))))
        ->toThrow(function (ValidationException $exception): void {
            expect(array_keys($exception->errors()))->toBe(['fonts.heading']);
        });

    ThemeFont::factory()->create(['family' => 'VT323']);

    expect(fn () => $validator->validate(ThemeDocumentData::ofParts([], [], null, new ThemeFontsData(heading: 'VT323', body: 'VT323'))))
        ->not->toThrow(ValidationException::class);
});

it('refuses a family that could break out of the stylesheet even when a row carries it', function (): void {
    ThemeFont::factory()->create(['family' => 'Bad"Font;}']);

    expect(fn () => app(ThemeDocumentValidator::class)->validate(ThemeDocumentData::ofParts([], [], null, new ThemeFontsData(body: 'Bad"Font;}'))))
        ->toThrow(function (ValidationException $exception): void {
            expect(array_keys($exception->errors()))->toBe(['fonts.body']);
        });
});
