<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Jobs\RekeyGalleryMedia;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Models\MediaItem;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('gallery', $this->brand);
});

it('moves every image behind the epoch even across several chunks', function (): void {
    $gallery = Gallery::factory()->create(['state' => 'published', 'published_at' => now()]);
    $images = collect(range(1, 5))->map(fn () => galleryReadyImage($gallery));
    $old = $images->map(fn (GalleryImage $image) => MediaItem::withoutBrandScope()->findOrFail($image->media_item_id))
        ->map(fn (MediaItem $item) => [$item->disk, $item->path, ...array_values($item->variants)]);

    $gallery->forceFill(['visibility' => GalleryVisibility::Members, 'storage_epoch' => 2])->save();

    (new RekeyGalleryMedia($gallery->id, 2))->handle(app(ProtectedMedia::class));

    foreach ($images as $index => $image) {
        $item = MediaItem::withoutBrandScope()->findOrFail($image->media_item_id);
        $disk = $old[$index][0];
        $oldKeys = array_slice($old[$index], 1);

        expect($image->refresh()->storage_epoch)->toBe(2)
            ->and($item->path)->not->toBe($old[$index][1])
            ->and(Storage::disk($disk)->exists($item->path))->toBeTrue()
            ->and(Storage::disk($disk)->exists($item->variants['thumb']))->toBeTrue()
            ->and(app(ProtectedMedia::class)->respond($item->id, 'thumb', 'private, max-age=300')->getStatusCode())->toBe(200);

        foreach ($oldKeys as $key) {
            expect(Storage::disk($disk)->exists($key))->toBeFalse();
        }
    }

    // A second run finds nothing behind the epoch and moves nothing.
    $paths = MediaItem::withoutBrandScope()->whereIn('id', $images->pluck('media_item_id'))->pluck('path', 'id');
    (new RekeyGalleryMedia($gallery->id, 2))->handle(app(ProtectedMedia::class));

    expect(MediaItem::withoutBrandScope()->whereIn('id', $images->pluck('media_item_id'))->pluck('path', 'id')->all())->toBe($paths->all());
});
