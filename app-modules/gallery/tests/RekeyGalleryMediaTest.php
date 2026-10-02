<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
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

    (new RekeyGalleryMedia($gallery->id, 2, 100))->handle(app(ProtectedMedia::class));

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

it('handles a bounded slice per run and queues the next one until the gallery stops moving', function (): void {
    $gallery = Gallery::factory()->create(['state' => 'published', 'published_at' => now()]);
    $images = collect(range(1, 5))->map(fn () => galleryReadyImage($gallery));
    $gallery->forceFill(['visibility' => GalleryVisibility::Members, 'storage_epoch' => 2])->save();
    Queue::fake();

    $runs = 0;
    $job = new RekeyGalleryMedia($gallery->id, 2, 2);

    while ($job !== null) {
        $job->handle(app(ProtectedMedia::class));
        $runs++;
        $behind = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->where('storage_epoch', '<', 2)->count();
        $next = Queue::pushedJobs()[RekeyGalleryMedia::class][$runs - 1]['job'] ?? null;

        // Each run moves two images at most, and queues a follow-up exactly while some remain.
        expect($behind)->toBe(max(0, 5 - 2 * $runs))
            ->and($next !== null)->toBe($behind > 0)
            ->and($gallery->refresh()->isMoving())->toBe($behind > 0);

        $job = $next;
    }

    expect($runs)->toBe(3)
        ->and($images->every(fn (GalleryImage $image): bool => $image->refresh()->storage_epoch === 2))->toBeTrue();
});

it('never lets two runs for one gallery overlap', function (): void {
    $middleware = (new RekeyGalleryMedia('01k0000000000000000000000a'))->middleware();

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0]->key)->toBe('gallery-rekey:01k0000000000000000000000a');
});
