<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Gallery\Actions\UploadGalleryImage;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Events\GalleryImageProcessed;
use Konventix\Gallery\Jobs\ProcessGalleryImage;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Models\MediaItem;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('gallery', $this->brand);
    [$this->operator, $this->editor] = galleryConsole($this->brand);
    $this->gallery = Gallery::factory()->create();
    $this->url = "http://{$this->operator->admin_host}/admin/galleries/{$this->gallery->id}/images";
});

function galleryUpload(string $bytes, string $name, string $mime): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'up');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $name, $mime, null, true);
}

it('stores the original out of the picker, renders variants and orders by capture time', function (): void {
    Event::fake([GalleryImageProcessed::class]);

    $row = $this->actingAs($this->editor)
        ->post($this->url, ['file' => galleryUpload(platformJpegWithExif(1600, 1200), 'IMG_0001.jpg', 'image/jpeg')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('originalFilename', 'IMG_0001.jpg')
        ->json();

    $image = GalleryImage::withoutBrandScope()->findOrFail($row['id']);
    $media = MediaItem::withoutBrandScope()->findOrFail($image->media_item_id);

    expect($image->processing_state)->toBe(ImageProcessingState::Ready)
        ->and($image->original_filename)->toBe('IMG_0001.jpg')
        ->and($image->captured_at?->toIso8601String())->toBe('2026-07-18T21:15:03+00:00')
        ->and($image->sort_key)->toStartWith('n20260718211503')
        ->and($media->access->value)->toBe('protected')
        ->and(array_keys($media->variants))->toBe(['thumb', 'large'])
        ->and(DB::table('media_usages')->where('media_item_id', $media->id)->where('module', 'gallery')->where('entity_type', 'image')->exists())->toBeTrue();
    Event::assertDispatched(GalleryImageProcessed::class, fn (GalleryImageProcessed $event): bool => $event->outcome === 'ready');
});

it('keeps only a bare, bounded client file name', function (): void {
    expect(UploadGalleryImage::sanitizeFilename('C:\\Users\\me\\..\\IMG 1.jpg'))->toBe('IMG 1.jpg')
        ->and(UploadGalleryImage::sanitizeFilename("a\0b\n.jpg"))->toBe('ab.jpg')
        ->and(UploadGalleryImage::sanitizeFilename(str_repeat('x', 400).'.jpg'))->toHaveLength(255)
        ->and(UploadGalleryImage::sanitizeFilename('/'))->toBeNull();
});

it('refuses HEIC with a message even when renamed, and files over 30 MB', function (): void {
    $heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\0", 64);

    $this->actingAs($this->editor)
        ->post($this->url, ['file' => galleryUpload($heic, 'IMG_0002.HEIC', 'image/heic')], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', __('HEIC photos cannot be processed yet. Export them as JPEG and upload again.'));

    $this->actingAs($this->editor)
        ->post($this->url, ['file' => galleryUpload($heic, 'IMG_0003.jpg', 'image/jpeg')], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', __('HEIC photos cannot be processed yet. Export them as JPEG and upload again.'));

    $this->actingAs($this->editor)
        ->post($this->url, ['file' => UploadedFile::fake()->create('huge.jpg', 30721, 'image/jpeg')], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file');

    expect(GalleryImage::withoutBrandScope()->count())->toBe(0);
});

it('accepts exactly 30 MB as far as the size rule goes', function (): void {
    $response = $this->actingAs($this->editor)
        ->post($this->url, ['file' => UploadedFile::fake()->create('edge.jpg', 30720, 'image/jpeg')], ['Accept' => 'application/json']);

    // The bytes are no image, so the type rule refuses — but not the size rule.
    expect(collect($response->json('errors.file'))->contains(fn (string $message): bool => str_contains($message, '30720')))->toBeFalse()
        ->and($response->json('errors.file.0'))->toBe(__('Upload a JPEG, PNG or WebP image.'));
});

it('refuses an image with more than 50 megapixels before storing it', function (): void {
    // A PNG header claiming 10000 × 6000 pixels is enough for getimagesize().
    $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 10000, 6000)."\x08\x02\x00\x00\x00".pack('N', 0);

    $this->actingAs($this->editor)
        ->post($this->url, ['file' => galleryUpload($png, 'wide.png', 'image/png')], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', __('This image has more than 50 megapixels. Scale it down and upload again.'));
});

it('marks an undecodable image failed and counts it', function (): void {
    Event::fake([GalleryImageProcessed::class]);
    Queue::fake();
    $image = GalleryImage::factory()->create(['gallery_id' => $this->gallery->id, 'media_item_id' => (string) Str::ulid()]);

    (new ProcessGalleryImage($image->id))->handle(app(ProtectedMedia::class));

    expect($image->refresh()->processing_state)->toBe(ImageProcessingState::Failed);
    Event::assertDispatched(GalleryImageProcessed::class, fn (GalleryImageProcessed $event): bool => $event->outcome === 'failed');
});

it('moves an image rendered after its gallery turned restricted onto fresh keys', function (): void {
    $this->gallery->forceFill(['state' => 'published', 'published_at' => now()])->save();
    Queue::fake([ProcessGalleryImage::class]);
    $row = $this->actingAs($this->editor)
        ->post($this->url, ['file' => galleryUpload(platformJpegWithExif(800, 600), 'a.jpg', 'image/jpeg')], ['Accept' => 'application/json'])
        ->json();
    $image = GalleryImage::withoutBrandScope()->findOrFail($row['id']);
    $before = MediaItem::withoutBrandScope()->findOrFail($image->media_item_id)->path;

    // The organiser restricts the gallery while the image is still queued.
    $this->gallery->forceFill(['visibility' => GalleryVisibility::Members, 'storage_epoch' => 2])->save();
    (new ProcessGalleryImage($image->id))->handle(app(ProtectedMedia::class));

    $media = MediaItem::withoutBrandScope()->findOrFail($image->media_item_id);

    expect($media->path)->not->toBe($before)
        ->and($media->access->value)->toBe('protected')
        ->and($image->refresh()->storage_epoch)->toBe(2);
});
