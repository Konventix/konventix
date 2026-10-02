<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Gallery\Actions\CreateGallery;
use Konventix\Gallery\Actions\DeleteGallery;
use Konventix\Gallery\Actions\MoveGalleryImages;
use Konventix\Gallery\Actions\PublishGallery;
use Konventix\Gallery\Actions\RemoveGalleryImages;
use Konventix\Gallery\Actions\ReorderGalleryImages;
use Konventix\Gallery\Actions\UnpublishGallery;
use Konventix\Gallery\Actions\UpdateGallery;
use Konventix\Gallery\Actions\UpdateGalleryImage;
use Konventix\Gallery\Data\GalleryInput;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Models\MediaItem;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('gallery', $this->brand);
});

function galleryInput(array $overrides = []): GalleryInput
{
    return GalleryInput::from([
        'name' => 'Summer LAN',
        'slug' => 'summer-lan',
        'description' => null,
        'eventId' => null,
        'visibility' => 'public',
        'commentMode' => 'open',
        'coverImageId' => null,
        ...$overrides,
    ]);
}

it('needs an event for event visibility and refuses a taken slug and the reserved one', function (): void {
    $create = app(CreateGallery::class);
    $create->handle((string) $this->brand->getKey(), galleryInput());

    expect(fn () => $create->handle((string) $this->brand->getKey(), galleryInput(['slug' => 'other', 'visibility' => 'event'])))->toThrow(GalleryRefused::class)
        ->and(fn () => $create->handle((string) $this->brand->getKey(), galleryInput()))->toThrow(GalleryRefused::class)
        ->and(fn () => GalleryInput::validateAndCreate([...galleryInput()->toArray(), 'slug' => 'media']))->toThrow(ValidationException::class);
});

it('publishes only with a ready image', function (): void {
    $gallery = Gallery::factory()->create();

    expect(fn () => app(PublishGallery::class)->handle($gallery))->toThrow(GalleryRefused::class);

    galleryReadyImage($gallery);

    expect(app(PublishGallery::class)->handle($gallery)->state)->toBe(GalleryState::Published);
});

it('moves a public gallery\'s images to new keys when it turns restricted, so old URLs stop working', function (): void {
    $gallery = Gallery::factory()->published()->create();
    $image = galleryReadyImage($gallery);
    $oldPath = MediaItem::withoutBrandScope()->findOrFail($image->media_item_id)->variants['thumb'];
    $this->get("/media/{$image->media_item_id}/thumb")->assertOk();

    app(UpdateGallery::class)->handle($gallery, galleryInput(['slug' => $gallery->slug, 'visibility' => 'members']));

    $media = MediaItem::withoutBrandScope()->findOrFail($image->media_item_id);

    expect($gallery->refresh()->storage_epoch)->toBe(2)
        ->and($gallery->isMoving())->toBeFalse() // the sync queue already ran RekeyGalleryMedia
        ->and($media->access->value)->toBe('protected')
        ->and($media->variants['thumb'])->not->toBe($oldPath)
        ->and(Storage::disk('media')->exists($oldPath))->toBeFalse();
    $this->get("/media/{$image->media_item_id}/thumb")->assertNotFound();
});

it('releases a restricted gallery\'s images when it turns public, and restricts them again when unpublished', function (): void {
    $gallery = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create();
    $image = galleryReadyImage($gallery);

    app(UpdateGallery::class)->handle($gallery, galleryInput(['slug' => $gallery->slug]));
    $released = MediaItem::withoutBrandScope()->findOrFail($image->media_item_id)->access->value;
    app(UnpublishGallery::class)->handle($gallery->refresh());

    expect($released)->toBe('public')
        ->and(MediaItem::withoutBrandScope()->findOrFail($image->media_item_id)->access->value)->toBe('protected')
        ->and($gallery->refresh()->storage_epoch)->toBe(2);
});

it('keeps the organiser\'s order and refuses ids of another gallery', function (): void {
    $gallery = Gallery::factory()->create();
    [$a, $b, $c] = [galleryReadyImage($gallery), galleryReadyImage($gallery), galleryReadyImage($gallery)];

    app(ReorderGalleryImages::class)->handle($gallery, [$c->id, $a->id, $b->id]);

    expect($gallery->readyImages()->pluck('id')->all())->toBe([$c->id, $a->id, $b->id])
        ->and(fn () => app(ReorderGalleryImages::class)->handle($gallery, [(string) Str::ulid()]))->toThrow(GalleryRefused::class);
});

it('moves images into a restricted gallery and restricts them on the way', function (): void {
    $public = Gallery::factory()->published()->create();
    $members = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['slug' => 'members-only']);
    $image = galleryReadyImage($public);

    app(MoveGalleryImages::class)->handle($public, $members, [$image->id]);

    expect($image->refresh()->gallery_id)->toBe($members->id)
        ->and(MediaItem::withoutBrandScope()->findOrFail($image->media_item_id)->access->value)->toBe('protected');
});

it('deletes a gallery with its images, files and interactions', function (): void {
    $gallery = Gallery::factory()->published()->create();
    $image = galleryReadyImage($gallery);
    DB::table('interaction_subject_counters')->insert(['id' => (string) Str::ulid(), 'brand_id' => $this->brand->getKey(), 'module' => 'gallery', 'subject_type' => 'image', 'subject_id' => $image->id, 'reaction_count' => 3, 'comment_count' => 0, 'open_report_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $path = MediaItem::withoutBrandScope()->findOrFail($image->media_item_id)->path;

    app(DeleteGallery::class)->handle($gallery);

    expect(Gallery::query()->find($gallery->id))->toBeNull()
        ->and(MediaItem::withoutBrandScope()->find($image->media_item_id))->toBeNull()
        ->and(Storage::disk('media')->exists($path))->toBeFalse()
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $image->id)->exists())->toBeFalse();
});

it('deletes failed and pending images with their original file and media row, and removes them on request', function (): void {
    $gallery = Gallery::factory()->published()->create();
    $ready = galleryReadyImage($gallery);
    $failed = galleryReadyImage($gallery);
    $failed->forceFill(['processing_state' => ImageProcessingState::Failed])->save();
    $failedMedia = MediaItem::withoutBrandScope()->findOrFail($failed->media_item_id);
    $failedPath = $failedMedia->path;

    expect(app(RemoveGalleryImages::class)->handle($gallery, [$failed->id]))->toBe(1)
        ->and(MediaItem::withoutBrandScope()->find($failed->media_item_id))->toBeNull()
        ->and(Storage::disk('media')->exists($failedPath))->toBeFalse()
        ->and(GalleryImage::withoutBrandScope()->find($ready->id))->not->toBeNull();

    $other = galleryReadyImage($gallery);
    $other->forceFill(['processing_state' => ImageProcessingState::Failed])->save();
    $otherPath = MediaItem::withoutBrandScope()->findOrFail($other->media_item_id)->path;

    app(DeleteGallery::class)->handle($gallery);

    expect(MediaItem::withoutBrandScope()->find($other->media_item_id))->toBeNull()
        ->and(Storage::disk('media')->exists($otherPath))->toBeFalse()
        ->and(GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->exists())->toBeFalse();
});

it('rekeys an image moved out of a gallery that has not finished moving', function (): void {
    $from = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['storage_epoch' => 2]);
    $to = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['storage_epoch' => 1]);
    $image = galleryReadyImage($from, ['storage_epoch' => 1]);
    $oldPath = MediaItem::withoutBrandScope()->findOrFail($image->media_item_id)->path;

    app(MoveGalleryImages::class)->handle($from, $to, [$image->id]);

    expect(MediaItem::withoutBrandScope()->findOrFail($image->media_item_id)->path)->not->toBe($oldPath)
        ->and(Storage::disk('media')->exists($oldPath))->toBeFalse();
});

it('trims captions and turns empty ones into null', function (): void {
    $image = galleryReadyImage(Gallery::factory()->create());

    $updated = app(UpdateGalleryImage::class)->handle($image, '  Final  ', '   ');

    expect($updated->refresh()->caption)->toBe('Final')->and($updated->alt_text)->toBeNull();
});
