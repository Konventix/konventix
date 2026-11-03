<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Gallery\Media\GalleryUploadReferences;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Actions\PruneUnattachedUploads;
use Konventix\Platform\Media\UploadReferences;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\MediaUsage;

/**
 * #426: a gallery image is spared by its `MediaUsage` row, and by this
 * module's own answer when that row is gone.
 */
it('is tagged for the unattached-upload sweep', function (): void {
    $tagged = collect(iterator_to_array(app()->tagged(UploadReferences::TAG), false))->map(fn (object $r): string => $r::class);

    expect($tagged)->toContain(GalleryUploadReferences::class);
});

it('keeps an old protected gallery image whose usage row is gone', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');
    $gallery = Gallery::factory()->create(['brand_id' => $brand->getKey()]);
    $image = galleryReadyImage($gallery);
    $loose = galleryReadyImage($gallery);
    $loose->delete();

    MediaItem::withoutBrandScope()->whereKey([$image->media_item_id, $loose->media_item_id])->update(['access' => 'protected', 'created_at' => now()->subDays(30)]);
    MediaUsage::withoutBrandScope()->whereIn('media_item_id', [$image->media_item_id, $loose->media_item_id])->delete();

    $result = app(PruneUnattachedUploads::class)->handle(7);

    expect($result['referenced'])->toBe(1)
        ->and($result['deleted'])->toBe(1)
        ->and(MediaItem::withoutBrandScope()->whereKey($image->media_item_id)->exists())->toBeTrue()
        ->and(MediaItem::withoutBrandScope()->whereKey($loose->media_item_id)->exists())->toBeFalse();
});
