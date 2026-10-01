<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Data\ThemeFontsData;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;

/**
 * The console's font list (D-THM-03): operator-only, and a font a theme
 * uses cannot be deleted (Review Focus 4).
 */
const THEME_FONT_ADMIN_CAPABILITIES = ['platform.access-admin', 'platform.manage-theme-catalogue'];

beforeEach(function (): void {
    Storage::fake('media');
});

it('lists the fonts and marks the families a theme uses', function (): void {
    [, $admin] = operatorWithThemeAdmin(THEME_FONT_ADMIN_CAPABILITIES);
    ThemeFont::factory()->create(['family' => 'VT323', 'display_name' => 'VT323 Regular']);
    ThemeFont::factory()->create(['family' => 'Comic Neue', 'display_name' => 'Comic Neue Regular']);
    Theme::factory()->withDocument(ThemeDocumentData::ofParts([], [], null, new ThemeFontsData(body: 'VT323')))->create();

    $this->actingAs($admin)
        ->get('http://admin.theme.test/admin/theme-fonts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/theme-fonts/Index')
            // Derivation: ordered by family — "Comic Neue" before "VT323".
            ->where('fonts.0.family', 'Comic Neue')
            ->where('fonts.0.inUse', false)
            ->where('fonts.1.family', 'VT323')
            ->where('fonts.1.inUse', true));
});

it('uploads a font through the console', function (): void {
    [, $admin] = operatorWithThemeAdmin(THEME_FONT_ADMIN_CAPABILITIES);

    $this->actingAs($admin)
        ->post('http://admin.theme.test/admin/theme-fonts', [
            'file' => UploadedFile::fake()->createWithContent('vt323.woff2', "wOF2\x00\x01font"),
            'displayName' => 'VT323 Regular',
            'family' => 'VT323',
            'weights' => ['400'],
            'styles' => ['normal'],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('http://admin.theme.test/admin/theme-fonts');

    $font = ThemeFont::query()->sole();

    expect($font->family)->toBe('VT323')
        ->and($font->uploaded_by_user_id)->toBe((string) $admin->getKey());

    Storage::disk('media')->assertExists($font->path);
});

it('refuses a family name that could break out of a stylesheet', function (): void {
    [, $admin] = operatorWithThemeAdmin(THEME_FONT_ADMIN_CAPABILITIES);

    $this->actingAs($admin)
        ->post('http://admin.theme.test/admin/theme-fonts', [
            'file' => UploadedFile::fake()->createWithContent('bad.woff2', 'wOF2bad'),
            'displayName' => 'Bad',
            'family' => 'Bad"Font;}',
            'weights' => ['400'],
            'styles' => ['normal'],
        ])
        ->assertSessionHasErrors('family');

    expect(ThemeFont::query()->count())->toBe(0);
});

it('updates a font and refuses to delete one a theme uses', function (): void {
    [, $admin] = operatorWithThemeAdmin(THEME_FONT_ADMIN_CAPABILITIES);
    $font = ThemeFont::factory()->create(['family' => 'VT323']);
    Theme::factory()->withDocument(ThemeDocumentData::ofParts([], [], null, new ThemeFontsData(heading: 'VT323')))->create();

    $this->actingAs($admin)
        ->put("http://admin.theme.test/admin/theme-fonts/{$font->getKey()}", [
            'displayName' => 'VT323 Display',
            'family' => 'VT323',
            'weights' => ['400', '700'],
            'styles' => ['normal'],
        ])
        ->assertSessionHasNoErrors();

    expect($font->refresh()->display_name)->toBe('VT323 Display')
        ->and($font->weights)->toBe([400, 700]);

    $this->actingAs($admin)
        ->delete("http://admin.theme.test/admin/theme-fonts/{$font->getKey()}")
        ->assertSessionHasErrors('font');

    expect(ThemeFont::query()->count())->toBe(1);
});

it('403s the font list for a brand console user, even one who edits the brand theme', function (): void {
    [, , $brand] = operatorWithThemeAdmin(THEME_FONT_ADMIN_CAPABILITIES);
    $brandUser = brandConsoleUser($brand, ['platform.access-admin', 'platform.manage-brand-theme']);

    $this->actingAs($brandUser)
        ->get('http://admin.theme.test/admin/theme-fonts')
        ->assertForbidden();
});

it('403s every font write for a brand console user', function (string $method, string $path): void {
    [, , $brand] = operatorWithThemeAdmin(THEME_FONT_ADMIN_CAPABILITIES);
    $brandUser = brandConsoleUser($brand, ['platform.access-admin', 'platform.manage-brand-theme']);
    $font = ThemeFont::factory()->create(['family' => 'VT323']);

    $payload = [
        'file' => UploadedFile::fake()->createWithContent('vt323.woff2', "wOF2\x00\x01font"),
        'displayName' => 'VT323 Display',
        'family' => 'VT323',
        'weights' => ['400'],
        'styles' => ['normal'],
    ];

    $this->actingAs($brandUser)
        ->{strtolower($method)}('http://admin.theme.test/admin/theme-fonts'.str_replace('{font}', (string) $font->getKey(), $path), $payload)
        ->assertForbidden();

    expect(ThemeFont::query()->count())->toBe(1);
})->with([
    'store' => ['POST', ''],
    'update' => ['PUT', '/{font}'],
    'destroy' => ['DELETE', '/{font}'],
]);
