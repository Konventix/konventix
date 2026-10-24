<?php

declare(strict_types=1);

use Konventix\Messaging\Branding\BrandMailIdentityResolver;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\MediaItem;

/**
 * The branded mail header is filled with the accent colour; its logo is the
 * variant that reads on it (production 2026-10-14: SXLAN's near-black accent
 * showed the black light-mode mark).
 */
it('picks the logo variant that reads on the header colour', function (string $accent, ?string $light, ?string $dark, ?string $expected): void {
    expect(BrandMailIdentityResolver::logoForHeader($light, $dark, $accent))->toBe($expected);
})->with([
    'dark accent takes the dark logo' => ['hsl(0 0% 9%)', 'light.png', 'dark.png', 'dark.png'],
    'dark hex accent takes the dark logo (what the resolver hands in, #629)' => ['#171717', 'light.png', 'dark.png', 'dark.png'],
    'light hex accent takes the normal logo' => ['#fafafa', 'light.png', 'dark.png', 'light.png'],
    'light accent takes the normal logo' => ['#fde047', 'light.png', 'dark.png', 'light.png'],
    'dark accent without a dark logo falls back' => ['#111827', 'light.png', null, 'light.png'],
    'light accent without a normal logo falls back' => ['rgb(250, 250, 250)', null, 'dark.png', 'dark.png'],
    'an unparseable accent counts as light' => ['not-a-colour', 'light.png', 'dark.png', 'light.png'],
    'no logo at all' => ['hsl(0 0% 9%)', null, null, null],
]);

it('renders the dark-mode logo in a mail of a brand with a dark accent', function (): void {
    $brand = $this->withBrand();

    $light = MediaItem::factory()->make(['alt_text' => 'mark']);
    $light->brand_id = $brand->getKey();
    $light->save();
    $dark = MediaItem::factory()->make(['alt_text' => 'mark']);
    $dark->brand_id = $brand->getKey();
    $dark->save();
    $brand->forceFill(['logo_media_id' => $light->getKey(), 'logo_dark_media_id' => $dark->getKey()])->save();

    $identity = app(BrandMailIdentityResolver::class)->for($brand->getKey());

    $media = app(MediaLibrary::class);

    expect($identity->accentColor)->toBe('#171717')
        ->and($media->urlFor($dark->getKey()))->not->toBe($media->urlFor($light->getKey()))
        ->and($identity->logoUrl)->toBe($media->urlFor($dark->getKey()));
});
