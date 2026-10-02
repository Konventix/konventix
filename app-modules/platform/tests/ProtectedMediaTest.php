<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Media\ImageRenderer;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Media\VariantFit;
use Konventix\Platform\Media\VariantSpec;
use Konventix\Platform\Models\MediaItem;

function platformStoreProtected(string $brandId, MediaAccess $access, string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'kvx').'.jpg';
    file_put_contents($path, $bytes);

    return app(ProtectedMedia::class)->store($brandId, new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true), $access, null);
}

beforeEach(fn () => Storage::fake('media'));

it('reads the capture time and renders variants without any EXIF or GPS left', function (): void {
    $brand = $this->withBrand();
    $id = platformStoreProtected((string) $brand->getKey(), MediaAccess::Protected, platformJpegWithExif(1200, 800));
    $media = app(ProtectedMedia::class);

    expect($media->captureTime($id)?->toIso8601String())->toBe('2026-07-18T21:15:03+00:00')
        ->and($media->renderVariants($id, [new VariantSpec('thumb', VariantFit::Square, 360), new VariantSpec('large', VariantFit::LongEdge, 2048)]))->toBeTrue();

    $item = MediaItem::withoutBrandScope()->findOrFail($id);
    $thumb = (string) Storage::disk('media')->get($item->variants['thumb']);
    $large = (string) Storage::disk('media')->get($item->variants['large']);

    expect(getimagesizefromstring($thumb))->toMatchArray([0 => 360, 1 => 360])
        ->and(getimagesizefromstring($large))->toMatchArray([0 => 1200, 1 => 800])
        ->and($thumb.$large)->not->toContain('Exif')
        ->and($thumb.$large)->not->toContain('GPS');
});

it('turns an image the camera stored sideways upright', function (): void {
    $bytes = platformJpegWithExif(400, 200, orientation: 6);

    $large = app(ImageRenderer::class)->render($bytes, [new VariantSpec('large', VariantFit::LongEdge, 2048)])['large'];

    expect(getimagesizefromstring($large))->toMatchArray([0 => 200, 1 => 400]);
});

it('answers null for bytes that are no image', function (): void {
    expect(app(ImageRenderer::class)->render('not an image', [new VariantSpec('thumb', VariantFit::Square, 360)]))->toBeNull();
});

it('never serves or links protected media through the library, and keeps it out of the picker', function (): void {
    $brand = $this->withBrand();
    $id = platformStoreProtected((string) $brand->getKey(), MediaAccess::Protected, platformJpegWithExif(600, 400));

    $this->get("/media/{$id}")->assertNotFound();

    expect(app(MediaLibrary::class)->urlFor($id))->toBeNull()
        ->and(collect(app(MediaLibrary::class)->pickableImages((string) $brand->getKey()))->pluck('id')->all())->not->toContain($id)
        ->and(MediaItem::withoutBrandScope()->findOrFail($id)->path)->toMatch('#^'.$brand->getKey().'/protected/[a-z0-9]{40}/[a-z0-9]{26}\.jpg$#');
});

it('serves public gallery media by the library with a short cache and hides it from the picker', function (): void {
    $brand = $this->withBrand();
    $id = platformStoreProtected((string) $brand->getKey(), MediaAccess::Public, platformJpegWithExif(600, 400));

    $this->get("/media/{$id}")->assertOk()->assertHeader('Cache-Control', 'max-age=300, public');

    expect(collect(app(MediaLibrary::class)->pickableImages((string) $brand->getKey()))->pluck('id')->all())->not->toContain($id);
});

it('moves an item to new keys so the old ones stop answering', function (): void {
    $brand = $this->withBrand();
    $id = platformStoreProtected((string) $brand->getKey(), MediaAccess::Protected, platformJpegWithExif(600, 400));
    $media = app(ProtectedMedia::class);
    $media->renderVariants($id, [new VariantSpec('thumb', VariantFit::Square, 360)]);
    $before = MediaItem::withoutBrandScope()->findOrFail($id);

    $media->rekey($id);
    $after = MediaItem::withoutBrandScope()->findOrFail($id);

    expect($after->path)->not->toBe($before->path)
        ->and(Storage::disk('media')->exists($before->path))->toBeFalse()
        ->and(Storage::disk('media')->exists($before->variants['thumb']))->toBeFalse()
        ->and(Storage::disk('media')->exists($after->variants['thumb']))->toBeTrue();
});
