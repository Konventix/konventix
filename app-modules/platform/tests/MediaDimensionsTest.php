<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Platform\Actions\StoreMediaUpload;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\MediaItem;

/**
 * The media library keeps no dimension columns, so a consumer with a rule
 * about shape — Sponsoring's landscape logo (event sponsors design D-SPO-02)
 * — asks the library, which measures the stored original. No consumer ever
 * sees a disk or a path (ADR-0035).
 */
beforeEach(function (): void {
    Storage::fake('media');
});

it('measures the stored original of an uploaded image', function (): void {
    $brand = $this->withBrand();

    $item = app(StoreMediaUpload::class)->handle(
        brandId: $brand->getKey(),
        file: UploadedFile::fake()->image('wide.png', 400, 200),
        altText: null,
        uploadedByUserId: null,
    );

    // Derivation: GD wrote a 400×200 PNG; the thumb variant (smaller) must
    // not be what is measured.
    expect(app(MediaLibrary::class)->dimensionsOf($item->getKey()))->toBe(['width' => 400, 'height' => 200]);
});

it('answers null for an unknown id, a file missing on disk and bytes that are no image', function (): void {
    $this->withBrand();

    $missing = MediaItem::factory()->create(['path' => 'brand/gone.png']);

    Storage::disk('media')->put('brand/not-an-image.png', 'plain text, not a PNG');
    $garbage = MediaItem::factory()->create(['path' => 'brand/not-an-image.png']);

    $library = app(MediaLibrary::class);

    expect($library->dimensionsOf((string) Str::ulid()))->toBeNull()
        ->and($library->dimensionsOf($missing->getKey()))->toBeNull()
        ->and($library->dimensionsOf($garbage->getKey()))->toBeNull();
});
