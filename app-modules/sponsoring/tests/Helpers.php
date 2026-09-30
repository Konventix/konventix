<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Konventix\Platform\Actions\StoreMediaUpload;
use Konventix\Platform\Models\Brand;
use Konventix\Sponsoring\Data\SponsorInput;

/*
 * Sponsoring's shared test helpers. Here rather than in a *Test.php because
 * more than one file calls them, and under `--parallel` a worker loads only
 * the test files it was handed (.ai/rules/tests.md). Prefixed: helper names
 * are process-global across every module's tests.
 */

/**
 * A real image in `$brand`'s media library, `$width` × `$height` pixels,
 * uploaded through Platform's own action so `MediaLibrary::dimensionsOf()`
 * has bytes to measure. The caller fakes the media disk first
 * (`Storage::fake('media')`).
 */
function sponsoringLogo(Brand $brand, int $width = 400, int $height = 200): string
{
    return (string) app(StoreMediaUpload::class)->handle(
        brandId: (string) $brand->getKey(),
        file: UploadedFile::fake()->image('sponsor-'.Str::lower(Str::random(6)).'.png', $width, $height),
        altText: null,
        uploadedByUserId: null,
    )->getKey();
}

/**
 * A valid sponsor form for `$logoMediaId`, with any field overridden.
 *
 * @param  array<string, mixed>  $overrides
 */
function sponsoringInput(string $logoMediaId, array $overrides = []): SponsorInput
{
    return SponsorInput::from([
        'name' => 'Hexatech',
        'url' => 'https://hexatech.example',
        'logoMediaId' => $logoMediaId,
        'logoDarkMediaId' => null,
        'description' => null,
        'active' => true,
        ...$overrides,
    ]);
}
