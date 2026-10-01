<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\CompileThemeStylesheet;
use Konventix\Platform\Actions\DeleteThemeFont;
use Konventix\Platform\Actions\StoreThemeFont;
use Konventix\Platform\Actions\UpdateThemeFont;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Data\ThemeFontData;
use Konventix\Platform\Data\ThemeFontsData;
use Konventix\Platform\Data\ThemeFontUpdateData;
use Konventix\Platform\Data\ThemeFontUploadData;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Theming\ThemeUsage;

/**
 * The operator's font list (D-THM-03): WOFF2 only, stored by Konventix
 * under its content hash, and never pulled out from under a theme.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

function themeFontUpload(string $family = 'VT323', string $bytes = "wOF2\x00\x01\x00\x00font-bytes", array $weights = ['700', '400', '400'], array $styles = ['normal']): ThemeFontUploadData
{
    return ThemeFontUploadData::validateAndCreate([
        'file' => UploadedFile::fake()->createWithContent('font.woff2', $bytes),
        'displayName' => "{$family} Regular",
        'family' => $family,
        'weights' => $weights,
        'styles' => $styles,
    ]);
}

function themeFontThemeUsing(string $family): Theme
{
    return app(CompileThemeStylesheet::class)->handle(
        Theme::factory()->withDocument(ThemeDocumentData::ofParts([], [], null, new ThemeFontsData(heading: $family)))->create(),
    );
}

it('stores a WOFF2 file under its content hash on the operator media disk', function (): void {
    $bytes = "wOF2\x00\x01\x00\x00font-bytes";

    $font = app(StoreThemeFont::class)->handle(themeFontUpload(bytes: $bytes), null);

    // Derivation: the hash is the first 16 hex digits of the bytes' SHA-256;
    // weights arrive as form strings, unordered and repeated.
    $hash = substr(hash('sha256', $bytes), 0, 16);

    expect($font->disk)->toBe('media')
        ->and($font->file_hash)->toBe($hash)
        ->and($font->path)->toBe("theme-fonts/{$font->getKey()}/{$hash}.woff2")
        ->and($font->weights)->toBe([400, 700])
        ->and($font->styles)->toBe(['normal'])
        ->and($font->size_bytes)->toBe(strlen($bytes))
        ->and(Storage::disk('media')->get($font->path))->toBe($bytes);
});

it('refuses a file that is not WOFF2 and stores nothing', function (): void {
    expect(fn () => app(StoreThemeFont::class)->handle(themeFontUpload(bytes: 'OTTO-an-opentype-font'), null))
        ->toThrow(function (ValidationException $exception): void {
            expect(array_keys($exception->errors()))->toBe(['file']);
        });

    expect(ThemeFont::query()->count())->toBe(0)
        ->and(Storage::disk('media')->allFiles())->toBe([]);
});

it('refuses a family that could break out of a stylesheet', function (): void {
    expect(fn () => themeFontUpload(family: 'Bad"Font;}'))
        ->toThrow(function (ValidationException $exception): void {
            expect(array_keys($exception->errors()))->toBe(['family']);
        });
});

it('writes a new face into the file of every theme that names the family', function (): void {
    app(StoreThemeFont::class)->handle(themeFontUpload(), null);
    $theme = themeFontThemeUsing('VT323');
    $before = $theme->css_path;

    app(StoreThemeFont::class)->handle(themeFontUpload(bytes: "wOF2\x00\x02bold", weights: ['700'], styles: ['italic']), null);

    $css = (string) Storage::disk('media')->get((string) $theme->refresh()->css_path);

    // Derivation: two files of the family → two @font-face rules, so a new
    // content hash and a new file name.
    expect($theme->css_path)->not->toBe($before)
        ->and(substr_count($css, '@font-face{font-family:"VT323"'))->toBe(2);
});

it('refuses to delete a font whose family a theme names, and deletes an unused one with its file', function (): void {
    $used = app(StoreThemeFont::class)->handle(themeFontUpload(), null);
    themeFontThemeUsing('VT323');
    $unused = app(StoreThemeFont::class)->handle(themeFontUpload(family: 'Comic Neue', bytes: 'wOF2comic'), null);

    expect(fn () => app(DeleteThemeFont::class)->handle($used))
        ->toThrow(function (ValidationException $exception): void {
            expect(array_keys($exception->errors()))->toBe(['font']);
        });

    app(DeleteThemeFont::class)->handle($unused);

    expect(ThemeFont::query()->pluck('family')->all())->toBe(['VT323']);
    Storage::disk('media')->assertMissing($unused->path);
});

it('refuses to rename a family a theme names, and renames an unused one', function (): void {
    $used = app(StoreThemeFont::class)->handle(themeFontUpload(), null);
    themeFontThemeUsing('VT323');

    $rename = fn (ThemeFont $font, string $family): ThemeFont => app(UpdateThemeFont::class)->handle($font, ThemeFontUpdateData::validateAndCreate([
        'displayName' => 'Renamed',
        'family' => $family,
        'weights' => [400],
        'styles' => ['normal'],
    ]));

    expect(fn () => $rename($used, 'VT323 Pro'))
        ->toThrow(function (ValidationException $exception): void {
            expect(array_keys($exception->errors()))->toBe(['family']);
        });

    expect($rename($used, 'VT323')->display_name)->toBe('Renamed');

    $unused = app(StoreThemeFont::class)->handle(themeFontUpload(family: 'Comic Neue', bytes: 'wOF2comic'), null);

    expect($rename($unused, 'Comic Sans Neue')->family)->toBe('Comic Sans Neue');
});
it('lists the library ordered by family and name, flagging the families a theme names', function (): void {
    app(StoreThemeFont::class)->handle(themeFontUpload(family: 'VT323'), null);
    app(StoreThemeFont::class)->handle(themeFontUpload(family: 'Comic Neue', bytes: 'wOF2comic'), null);
    themeFontThemeUsing('VT323');

    $rows = ThemeFontData::library(app(ThemeUsage::class));

    expect(array_map(fn (ThemeFontData $row): string => $row->family, $rows))->toBe(['Comic Neue', 'VT323'])
        ->and(array_map(fn (ThemeFontData $row): bool => $row->inUse, $rows))->toBe([false, true]);
});
