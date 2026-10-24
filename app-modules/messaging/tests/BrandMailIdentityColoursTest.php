<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Branding\BrandMailIdentityResolver;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Theme;

/**
 * The header colours the identity hands the branded layout are plain
 * `#rrggbb` (#629), whatever shape the brand's default theme stored them in.
 */
function identityColoursThemedBrand(Brand $brand, string $accent, string $onAccent): void
{
    $theme = Theme::factory()
        ->withDocument(ThemeDocumentData::ofParts(['accent' => $accent, 'on-accent' => $onAccent], [], null, null))
        ->create();

    $brand->forceFill(['default_theme_id' => $theme->getKey()])->save();
}

it('hands the catalogue\'s own accent pair over as hex', function (): void {
    $brand = $this->withBrand();

    $identity = app(BrandMailIdentityResolver::class)->for($brand->getKey());

    expect($identity->accentColor)->toBe('#171717')
        ->and($identity->accentTextColor)->toBe('#fafafa');
});

it('converts the accent pair of the brand default theme, whatever shape it was stored in', function (string $accent, string $onAccent, string $expectedAccent, string $expectedText): void {
    $brand = $this->withBrand();
    identityColoursThemedBrand($brand, $accent, $onAccent);

    $identity = app(BrandMailIdentityResolver::class)->for($brand->getKey());

    expect($identity->accentColor)->toBe($expectedAccent)
        ->and($identity->accentTextColor)->toBe($expectedText);
})->with([
    'hsl with spaces' => ['hsl(280 60% 40%)', 'hsl(0 0% 98%)', '#7a29a3', '#fafafa'],
    'hsl with commas' => ['hsl(210, 50%, 40%)', 'hsl(0, 0%, 100%)', '#336699', '#ffffff'],
    'rgb' => ['rgb(17 24 39)', 'rgb(250, 250, 250)', '#111827', '#fafafa'],
    'hex' => ['#FDE047', '#111827', '#fde047', '#111827'],
]);

it('falls back to the catalogue pair — both colours — when one does not parse', function (string $accent, string $onAccent): void {
    Log::spy();
    $brand = $this->withBrand();
    identityColoursThemedBrand($brand, $accent, $onAccent);

    $identity = app(BrandMailIdentityResolver::class)->for($brand->getKey());

    // Never half a pair: a valid pale accent under the catalogue's pale text,
    // or the other way round, is the white-on-white header of #629 again.
    expect($identity->accentColor)->toBe('#171717')
        ->and($identity->accentTextColor)->toBe('#fafafa');

    Log::shouldHaveReceived('warning')->once();
})->with([
    'an accent no mail client can read' => ['oklch(0.2 0.1 200)', '#ffffff'],
    'an accent text no mail client can read' => ['#fde047', 'not-a-colour'],
    'neither' => ['var(--accent)', 'var(--on-accent)'],
]);

it('picks the logo for the header colour the fallback puts there', function (): void {
    $brand = $this->withBrand();

    $light = MediaItem::factory()->make(['alt_text' => 'mark']);
    $light->brand_id = $brand->getKey();
    $light->save();
    $dark = MediaItem::factory()->make(['alt_text' => 'mark']);
    $dark->brand_id = $brand->getKey();
    $dark->save();
    $brand->forceFill(['logo_media_id' => $light->getKey(), 'logo_dark_media_id' => $dark->getKey()])->save();
    identityColoursThemedBrand($brand, 'not-a-colour', '#ffffff');

    $identity = app(BrandMailIdentityResolver::class)->for($brand->getKey());

    // The header is the catalogue's near-black, so the white mark is the one
    // that reads — not the black one an unreadable accent used to pick while
    // the header itself had gone white.
    expect($identity->logoUrl)->toBe(app(MediaLibrary::class)->urlFor($dark->getKey()));
});
