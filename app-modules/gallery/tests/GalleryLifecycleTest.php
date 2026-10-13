<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
use Konventix\Gallery\Jobs\DeleteGalleryMedia;
use Konventix\Gallery\Jobs\RekeyGalleryMedia;
use Konventix\Gallery\Models\EventSummary;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Models\Brand;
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

it('deletes a gallery\'s rows in one go and its files in queued slices, leaving nothing behind', function (): void {
    $gallery = Gallery::factory()->published()->create();
    $images = collect(range(1, 3))->map(fn () => galleryReadyImage($gallery));
    $items = MediaItem::withoutBrandScope()->whereKey($images->pluck('media_item_id'))->get();
    $keys = $items->flatMap(fn (MediaItem $item): array => [$item->path, ...array_values($item->variants)]);
    Queue::fake();

    app(DeleteGallery::class)->handle($gallery);

    // The request did the rows only: the media is restricted, so nothing serves it meanwhile.
    expect(Gallery::query()->find($gallery->id))->toBeNull()
        ->and(GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->exists())->toBeFalse()
        ->and(MediaItem::withoutBrandScope()->whereKey($items->modelKeys())->pluck('access')->map->value->unique()->all())->toBe(['protected']);
    $this->get("/media/{$items[0]->id}/thumb")->assertNotFound();

    $jobs = collect(Queue::pushedJobs()[DeleteGalleryMedia::class] ?? [])->pluck('job');

    expect($jobs->flatMap->mediaIds->sort()->values()->all())->toBe(collect($items->modelKeys())->sort()->values()->all());

    // Each slice runs to the end, and running it again is harmless.
    $jobs->each(fn (DeleteGalleryMedia $job) => $job->handle(app(ProtectedMedia::class)));
    $jobs->each(fn (DeleteGalleryMedia $job) => $job->handle(app(ProtectedMedia::class)));

    expect(MediaItem::withoutBrandScope()->whereKey($items->modelKeys())->exists())->toBeFalse()
        ->and($keys->filter(fn (string $key): bool => Storage::disk('media')->exists($key))->all())->toBe([]);
});

it('queues the file deletes of many images in bounded slices', function (): void {
    Queue::fake();
    $ids = collect(range(1, DeleteGalleryMedia::BATCH * 2 + 1))->map(fn (): string => (string) Str::ulid())->all();

    DeleteGalleryMedia::queueFor($ids);

    Queue::assertPushed(DeleteGalleryMedia::class, 3);
    expect(collect(Queue::pushedJobs()[DeleteGalleryMedia::class])->map(fn (array $pushed): int => count($pushed['job']->mediaIds))->all())
        ->toBe([DeleteGalleryMedia::BATCH, DeleteGalleryMedia::BATCH, 1]);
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

it('answers slugTaken when another request wins the slug between the check and the insert', function (): void {
    $brandId = (string) $this->brand->getKey();
    Gallery::creating(function (Gallery $gallery) use ($brandId): void {
        DB::table('galleries')->insert(['id' => (string) Str::ulid(), 'brand_id' => $brandId, 'name' => 'Racer', 'slug' => $gallery->slug, 'created_at' => now(), 'updated_at' => now()]);
    });

    expect(fn () => app(CreateGallery::class)->handle($brandId, galleryInput(['slug' => 'raced'])))->toThrow(GalleryRefused::class);

    Gallery::flushEventListeners();
});

it('moves images into a restricted gallery without re-keying in the request and leaves that to the queued job', function (): void {
    $from = Gallery::factory()->published()->create();
    $to = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['slug' => 'members-only', 'storage_epoch' => 3]);
    $images = collect(range(1, 3))->map(fn () => galleryReadyImage($from));
    $paths = MediaItem::withoutBrandScope()->whereKey($images->pluck('media_item_id'))->pluck('path', 'id');
    Queue::fake();

    app(MoveGalleryImages::class)->handle($from, $to, $images->pluck('id')->all());

    Queue::assertPushed(RekeyGalleryMedia::class, 1);
    Queue::assertPushed(RekeyGalleryMedia::class, fn (RekeyGalleryMedia $job): bool => $job->galleryId === $to->id);

    $items = MediaItem::withoutBrandScope()->whereKey($images->pluck('media_item_id'))->get();

    // Restricted at once, still on the old keys, and the target shows "moving".
    expect($items->pluck('access')->map->value->unique()->all())->toBe(['protected'])
        ->and($items->pluck('path', 'id')->all())->toEqualCanonicalizing($paths->all())
        ->and($to->refresh()->isMoving())->toBeTrue();
    $this->get("/media/{$images[0]->media_item_id}/thumb")->assertNotFound();

    (new RekeyGalleryMedia($to->id))->handle(app(ProtectedMedia::class));

    expect($to->isMoving())->toBeFalse()
        ->and($images->every(fn (GalleryImage $image): bool => $image->refresh()->storage_epoch === 3))->toBeTrue()
        ->and(MediaItem::withoutBrandScope()->whereKey($images->pluck('media_item_id'))->pluck('path')->intersect($paths->values())->all())->toBe([]);
});

it('leaves an image whose rekey failed behind the target\'s epoch for the next run', function (): void {
    $from = Gallery::factory()->published()->create();
    $to = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['storage_epoch' => 3]);
    $image = galleryReadyImage($from);
    MediaItem::withoutBrandScope()->whereKey($image->media_item_id)->update(['disk' => 'no-such-disk']);
    app(RequestMemo::class)->forgetPrefix('media-item:');
    Queue::fake();

    app(MoveGalleryImages::class)->handle($from, $to, [$image->id]);

    expect(fn () => (new RekeyGalleryMedia($to->id))->handle(app(ProtectedMedia::class)))->toThrow(InvalidArgumentException::class)
        ->and($image->refresh()->gallery_id)->toBe($to->id)
        ->and($image->storage_epoch)->toBeLessThan($to->storage_epoch)
        ->and($to->isMoving())->toBeTrue();
});

it('does not queue a rekey for images that move between public galleries', function (): void {
    $from = Gallery::factory()->published()->create();
    $to = Gallery::factory()->published()->create(['slug' => 'other-public']);
    $image = galleryReadyImage($from);
    Queue::fake();

    app(MoveGalleryImages::class)->handle($from, $to, [$image->id]);

    Queue::assertNotPushed(RekeyGalleryMedia::class);
    expect($image->refresh()->storage_epoch)->toBe($to->storage_epoch);
});

it('refuses to move images between brands and clears the source cover of moved images', function (): void {
    $other = $this->withBrand(Brand::factory()->create(['operator_id' => $this->brand->operator_id, 'slug' => 'gal-lifecycle-other']));
    $foreign = Gallery::withoutBrandScope()->forceCreate(['brand_id' => $other->getKey(), 'name' => 'Foreign', 'slug' => 'foreign']);
    $this->withBrand($this->brand);
    $from = Gallery::factory()->published()->create();
    $to = Gallery::factory()->published()->create();
    $image = galleryReadyImage($from);
    $from->forceFill(['cover_image_id' => $image->id])->save();

    expect(fn () => app(MoveGalleryImages::class)->handle($from, $foreign, [$image->id]))->toThrow(GalleryRefused::class);

    app(MoveGalleryImages::class)->handle($from, $to, [$image->id]);

    expect($from->refresh()->cover_image_id)->toBeNull();
});

it('refuses another brand\'s event and a cover that is not one of the gallery\'s images', function (): void {
    $create = app(CreateGallery::class);
    $brandId = (string) $this->brand->getKey();
    $foreignEvent = (string) Str::ulid();
    $other = Brand::factory()->create(['operator_id' => $this->brand->operator_id, 'slug' => 'gal-lifecycle-ev']);
    EventSummary::withoutBrandScope()->forceCreate(['brand_id' => $other->getKey(), 'event_id' => $foreignEvent, 'name' => 'Theirs']);

    expect(fn () => $create->handle($brandId, galleryInput(['eventId' => $foreignEvent])))->toThrow(GalleryRefused::class, 'not one of the brand')
        ->and(fn () => $create->handle($brandId, galleryInput(['coverImageId' => (string) Str::ulid()])))->toThrow(GalleryRefused::class);

    $gallery = Gallery::factory()->create();
    $elsewhere = galleryReadyImage(Gallery::factory()->create());

    expect(fn () => app(UpdateGallery::class)->handle($gallery, galleryInput(['slug' => $gallery->slug, 'coverImageId' => $elsewhere->id])))->toThrow(GalleryRefused::class, 'cover');
});
