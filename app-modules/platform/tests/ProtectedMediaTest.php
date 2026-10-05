<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Platform\Media\ImageRenderer;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Media\VariantFit;
use Konventix\Platform\Media\VariantSpec;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;

function platformStoreProtected(string $brandId, MediaAccess $access, string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'kvx').'.jpg';
    file_put_contents($path, $bytes);

    return app(ProtectedMedia::class)->store($brandId, new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true), $access, null);
}

/**
 * The RIFF chunk fourccs of a WebP file.
 *
 * @return list<string>
 */
function platformWebpChunks(string $webp): array
{
    $chunks = [];

    for ($offset = 12; $offset + 8 <= strlen($webp);) {
        $chunks[] = substr($webp, $offset, 4);
        $offset += 8 + (int) unpack('V', substr($webp, $offset + 4, 4))[1] + (int) (unpack('V', substr($webp, $offset + 4, 4))[1] % 2);
    }

    return $chunks;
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
        ->and(platformWebpChunks($thumb))->not->toBeEmpty()
        ->and(platformWebpChunks($thumb))->not->toContain('EXIF', 'XMP ', 'ICCP')
        ->and(platformWebpChunks($large))->not->toContain('EXIF', 'XMP ', 'ICCP');

    if (function_exists('exif_read_data')) {
        // The fixture really carries GPS — otherwise the checks below prove nothing.
        $source = fopen('php://memory', 'r+b');
        fwrite($source, platformJpegWithExif(1200, 800));
        rewind($source);
        expect(@exif_read_data($source, null, true))->toHaveKey('GPS');

        foreach ([$thumb, $large] as $variant) {
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, $variant);
            rewind($stream);
            $read = @exif_read_data($stream, null, true);

            expect(is_array($read) ? array_keys($read) : [])->not->toContain('GPS')
                ->and(is_array($read) ? $read['EXIF'] ?? [] : [])->not->toHaveKey('DateTimeOriginal');
        }
    }
});

it('refuses to decode an image above the pixel cap', function (): void {
    // A valid 1x1 PNG header rewritten to claim 10000 x 10000 (100 MP): the size check must stop it before GD decodes.
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    $huge = substr($png, 0, 16).pack('NN', 10000, 10000).substr($png, 24);

    expect(getimagesizefromstring($huge)[0])->toBe(10000)
        ->and(app(ImageRenderer::class)->render($huge, [new VariantSpec('thumb', VariantFit::Square, 360)]))->toBeNull();
});

it('derives the stored key extension from the detected type, not the client name', function (): void {
    $brand = $this->withBrand();
    $path = tempnam(sys_get_temp_dir(), 'kvx');
    file_put_contents($path, platformJpegWithExif(100, 100));
    $id = app(ProtectedMedia::class)->store((string) $brand->getKey(), new UploadedFile($path, 'evil.svg', 'image/svg+xml', null, true), MediaAccess::Public, null);

    expect(MediaItem::withoutBrandScope()->findOrFail($id)->path)->toEndWith('.jpg');
});

it('answers 404 for a protected item variant and keeps the year cache for library items', function (): void {
    $brand = $this->withBrand();
    $id = platformStoreProtected((string) $brand->getKey(), MediaAccess::Protected, platformJpegWithExif(600, 400));
    app(ProtectedMedia::class)->renderVariants($id, [new VariantSpec('thumb', VariantFit::Square, 360)]);

    $this->get("/media/{$id}/thumb")->assertNotFound();

    $library = platformStoreProtected((string) $brand->getKey(), MediaAccess::Library, platformJpegWithExif(600, 400));

    $this->get("/media/{$library}")->assertOk();
    expect($this->get("/media/{$library}")->headers->get('Cache-Control'))->toContain('max-age=31536000')->toContain('immutable');
});

it('gives no data URI for gallery media, whose originals carry GPS', function (): void {
    $brand = $this->withBrand();
    $protected = platformStoreProtected((string) $brand->getKey(), MediaAccess::Protected, platformJpegWithExif(600, 400));
    $public = platformStoreProtected((string) $brand->getKey(), MediaAccess::Public, platformJpegWithExif(600, 400));
    $library = platformStoreProtected((string) $brand->getKey(), MediaAccess::Library, platformJpegWithExif(600, 400));
    $media = app(MediaLibrary::class);

    expect($media->dataUriFor($protected))->toBeNull()
        ->and($media->dataUriFor($public))->toBeNull()
        ->and($media->dataUriForPreferring($protected, ['thumb']))->toBeNull()
        ->and($media->dataUriForPreferring($public, ['thumb']))->toBeNull()
        ->and($media->dataUriFor($library))->toStartWith('data:image/jpeg');
});

it('keeps gallery media out of the brand asset pickers and the variant backfill', function (): void {
    $brand = $this->withBrand();
    $protected = platformStoreProtected((string) $brand->getKey(), MediaAccess::Protected, platformJpegWithExif(600, 400));
    $public = platformStoreProtected((string) $brand->getKey(), MediaAccess::Public, platformJpegWithExif(600, 400));

    $this->artisan('media:regenerate-variants')->assertSuccessful();

    expect(MediaItem::withoutBrandScope()->findOrFail($protected)->variants)->toBe([])
        ->and(MediaItem::withoutBrandScope()->findOrFail($public)->variants)->toBe([]);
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

it('serves public gallery variants by the library with a short cache and hides the item from the picker', function (): void {
    $brand = $this->withBrand();
    $id = platformStoreProtected((string) $brand->getKey(), MediaAccess::Public, platformJpegWithExif(600, 400));
    app(ProtectedMedia::class)->renderVariants($id, [new VariantSpec('thumb', VariantFit::Square, 360)]);

    $this->get("/media/{$id}/thumb")->assertOk()->assertHeader('Cache-Control', 'max-age=300, public');

    expect(collect(app(MediaLibrary::class)->pickableImages((string) $brand->getKey()))->pluck('id')->all())->not->toContain($id);
});

it('never serves or links a public gallery item\'s original, which carries GPS', function (): void {
    $brand = $this->withBrand();
    $id = platformStoreProtected((string) $brand->getKey(), MediaAccess::Public, platformJpegWithExif(600, 400));
    app(ProtectedMedia::class)->renderVariants($id, [new VariantSpec('thumb', VariantFit::Square, 360)]);
    $library = app(MediaLibrary::class);

    // Stripping `/thumb` off a handed-out URL gets nothing.
    $this->get("/media/{$id}/thumb")->assertOk();
    $this->get("/media/{$id}")->assertNotFound();

    expect($library->urlFor($id))->toBeNull()
        ->and($library->referenceFor($id))->toBeNull()
        ->and($library->urlsFor([$id]))->toBe([$id => null])
        ->and($library->urlsFor([$id], null, MediaAccess::Public))->toBe([$id => null])
        ->and($library->urlFor($id, 'thumb'))->toBeString();
});

it('keeps the original under a segment no variant key shares, so it cannot be derived from a handed-out key', function (): void {
    $brand = $this->withBrand();
    $id = platformStoreProtected((string) $brand->getKey(), MediaAccess::Public, platformJpegWithExif(600, 400));
    $media = app(ProtectedMedia::class);
    $media->renderVariants($id, [new VariantSpec('thumb', VariantFit::Square, 360), new VariantSpec('large', VariantFit::LongEdge, 2048)]);
    $segment = static fn (string $key): string => explode('/', $key)[2];

    $item = MediaItem::withoutBrandScope()->findOrFail($id);
    $originalDir = dirname($item->path);

    expect($item->path)->toMatch('#^'.$brand->getKey().'/protected/[a-z0-9]{40}/[a-z0-9]{26}\.jpg$#')
        ->and($item->variants['thumb'])->toMatch('#^'.$brand->getKey().'/protected/[a-z0-9]{40}/[a-z0-9]{26}\.thumb\.webp$#')
        ->and($segment($item->variants['thumb']))->toBe($segment($item->variants['large']))
        ->and($segment($item->variants['thumb']))->not->toBe($segment($item->path))
        // Nothing of the original sits next to a variant: every guess in a variant's folder misses.
        ->and(collect(Storage::disk('media')->files(dirname($item->variants['thumb'])))->filter(fn (string $file): bool => ! str_ends_with($file, '.webp'))->all())->toBe([])
        ->and(Storage::disk('media')->files($originalDir))->toBe([$item->path])
        ->and(app(MediaLibrary::class)->urlFor($id, 'thumb'))->not->toContain($segment($item->path));

    // Re-rendering keeps the variants' segment; a rekey moves both, still apart.
    $media->renderVariants($id, [new VariantSpec('thumb', VariantFit::Square, 360), new VariantSpec('large', VariantFit::LongEdge, 2048)]);
    expect(MediaItem::withoutBrandScope()->findOrFail($id)->variants)->toBe($item->variants);

    $media->rekey($id);
    $moved = MediaItem::withoutBrandScope()->findOrFail($id);

    expect($segment($moved->path))->not->toBe($segment($item->path))
        ->and($segment($moved->variants['thumb']))->not->toBe($segment($item->variants['thumb']))
        ->and($segment($moved->variants['thumb']))->not->toBe($segment($moved->path))
        ->and(Storage::disk('media')->exists($moved->path))->toBeTrue()
        ->and(Storage::disk('media')->exists($moved->variants['large']))->toBeTrue()
        ->and(Storage::disk('media')->exists($item->path))->toBeFalse();
});

it('separates an item written with its variants in the original\'s segment', function (): void {
    $brand = $this->withBrand();
    $id = platformStoreProtected((string) $brand->getKey(), MediaAccess::Public, platformJpegWithExif(600, 400));
    $media = app(ProtectedMedia::class);
    $media->renderVariants($id, [new VariantSpec('thumb', VariantFit::Square, 360)]);
    $item = MediaItem::withoutBrandScope()->findOrFail($id);
    // The pre-split layout: the thumb next to the original.
    $legacy = preg_replace('/\.jpg$/', '.thumb.webp', $item->path);
    Storage::disk('media')->move($item->variants['thumb'], $legacy);
    $item->forceFill(['variants' => ['thumb' => $legacy]])->save();

    $media->renderVariants($id, [new VariantSpec('thumb', VariantFit::Square, 360)]);
    $rendered = MediaItem::withoutBrandScope()->findOrFail($id);

    expect(dirname($rendered->variants['thumb']))->not->toBe(dirname($rendered->path))
        ->and(Storage::disk('media')->exists($legacy))->toBeFalse();
});

it('names no uploader file name on the media row or in the response', function (): void {
    $brand = $this->withBrand();
    $path = tempnam(sys_get_temp_dir(), 'kvx');
    file_put_contents($path, platformJpegWithExif(100, 100));
    $id = app(ProtectedMedia::class)->store((string) $brand->getKey(), new UploadedFile($path, "IMG_1_Erika-Mustermann\r\n.jpg", 'image/jpeg', null, true), MediaAccess::Public, null);
    app(ProtectedMedia::class)->renderVariants($id, [new VariantSpec('thumb', VariantFit::Square, 360)]);

    expect(MediaItem::withoutBrandScope()->findOrFail($id)->original_filename)->toBe('image.jpg')
        ->and($this->get("/media/{$id}/thumb")->assertOk()->headers->get('Content-Disposition'))->not->toContain('Mustermann')
        ->and(app(ProtectedMedia::class)->respond($id, 'thumb', 'private, max-age=300')->headers->get('Content-Disposition'))->toContain('image.webp');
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

it('hands out a public URL only for public media', function (): void {
    $brand = $this->withBrand();
    $public = platformStoreProtected((string) $brand->getKey(), MediaAccess::Public, platformJpegWithExif(600, 400));
    $protected = platformStoreProtected((string) $brand->getKey(), MediaAccess::Protected, platformJpegWithExif(600, 400));
    $media = app(ProtectedMedia::class);

    expect($media->publicUrl($public, 'thumb'))->toBeNull()
        ->and($media->publicUrl($protected, 'thumb'))->toBeNull();

    $media->renderVariants($public, [new VariantSpec('thumb', VariantFit::Square, 360)]);

    expect($media->publicUrl($public, 'thumb'))->toBeString()->toEndWith('.thumb.webp');
});

it('stores a GIF under a .gif key, protected, with a neutral name', function (): void {
    $brand = $this->withBrand();
    $path = tempnam(sys_get_temp_dir(), 'kvx');
    // The smallest valid GIF: the type is detected from the bytes, not the name.
    file_put_contents($path, (string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));

    $id = app(ProtectedMedia::class)->store((string) $brand->getKey(), new UploadedFile($path, 'IMG_Erika.gif', 'image/gif', null, true), MediaAccess::Protected, null);
    $item = MediaItem::withoutBrandScope()->findOrFail($id);

    expect($item->path)->toMatch('#^'.$brand->getKey().'/protected/[a-z0-9]{40}/[a-z0-9]{26}\.gif$#')
        ->and($item->mime_type)->toBe('image/gif')
        ->and($item->original_filename)->toBe('image.gif');
});

it('says an item is an unclaimed protected upload of a user only when every condition holds', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    $media = app(ProtectedMedia::class);
    $uploader = (string) Str::ulid();

    $upload = static function (MediaAccess $access) use ($brandId, $uploader): string {
        $path = tempnam(sys_get_temp_dir(), 'kvx');
        file_put_contents($path, platformJpegWithExif(100, 100));

        return app(ProtectedMedia::class)->store($brandId, new UploadedFile($path, 'a.jpg', 'image/jpeg', null, true), $access, $uploader);
    };

    $mine = $upload(MediaAccess::Protected);

    expect($media->isUnclaimedUploadBy($mine, $brandId, $uploader, 'competition'))->toBeTrue()
        // Somebody else, another brand, an unknown id.
        ->and($media->isUnclaimedUploadBy($mine, $brandId, (string) Str::ulid(), 'competition'))->toBeFalse()
        ->and($media->isUnclaimedUploadBy($mine, (string) Str::ulid(), $uploader, 'competition'))->toBeFalse()
        ->and($media->isUnclaimedUploadBy((string) Str::ulid(), $brandId, $uploader, 'competition'))->toBeFalse()
        // Public and library items are not protected uploads.
        ->and($media->isUnclaimedUploadBy($upload(MediaAccess::Public), $brandId, $uploader, 'competition'))->toBeFalse()
        ->and($media->isUnclaimedUploadBy($upload(MediaAccess::Library), $brandId, $uploader, 'competition'))->toBeFalse();

    // Another module's claim (a gallery image) rules it out; the asking module's own claim does not.
    app(MediaLibrary::class)->recordUsage($mine, 'competition', 'score_entry', (string) Str::ulid());
    expect($media->isUnclaimedUploadBy($mine, $brandId, $uploader, 'competition'))->toBeTrue();

    app(MediaLibrary::class)->recordUsage($mine, 'gallery', 'image', (string) Str::ulid());
    expect($media->isUnclaimedUploadBy($mine, $brandId, $uploader, 'competition'))->toBeFalse();
});

it('protects a library item written before it was protected: restricts it and moves every key under the protected prefix, idempotently', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::disk('media')->put("{$brandId}/legacy.png", 'original-bytes');
    Storage::disk('media')->put("{$brandId}/legacy.thumb.webp", 'thumb-bytes');
    $item = MediaItem::factory()->create([
        'path' => "{$brandId}/legacy.png",
        'variants' => ['thumb' => "{$brandId}/legacy.thumb.webp"],
    ]);
    $media = app(ProtectedMedia::class);

    $this->get("/media/{$item->id}")->assertOk();

    expect($media->protect($item->id))->toBeTrue();

    $moved = MediaItem::withoutBrandScope()->findOrFail($item->id);

    expect($moved->access)->toBe(MediaAccess::Protected)
        ->and($moved->path)->toMatch('#^'.$brandId.'/protected/[a-z0-9]{40}/legacy\.png$#')
        ->and($moved->variants['thumb'])->toMatch('#^'.$brandId.'/protected/[a-z0-9]{40}/legacy\.thumb\.webp$#')
        ->and(explode('/', $moved->variants['thumb'])[2])->not->toBe(explode('/', $moved->path)[2])
        ->and(Storage::disk('media')->exists("{$brandId}/legacy.png"))->toBeFalse()
        ->and(Storage::disk('media')->exists("{$brandId}/legacy.thumb.webp"))->toBeFalse()
        ->and(Storage::disk('media')->get($moved->path))->toBe('original-bytes')
        ->and(Storage::disk('media')->get($moved->variants['thumb']))->toBe('thumb-bytes');

    $this->get("/media/{$item->id}")->assertNotFound();

    // A second run has nothing to do and leaves the keys alone; an unknown id is no error.
    expect($media->protect($item->id))->toBeFalse()
        ->and(MediaItem::withoutBrandScope()->findOrFail($item->id)->path)->toBe($moved->path)
        ->and($media->protect((string) Str::ulid()))->toBeFalse();
});

it('removes a stale public copy at the old library keys of an item that is already protected and keyed', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::disk('media')->put("{$brandId}/legacy.png", 'original-bytes');
    Storage::disk('media')->put("{$brandId}/legacy.thumb.webp", 'thumb-bytes');
    $item = MediaItem::factory()->create([
        'path' => "{$brandId}/legacy.png",
        'variants' => ['thumb' => "{$brandId}/legacy.thumb.webp"],
    ]);
    $media = app(ProtectedMedia::class);

    expect($media->protect($item->id))->toBeTrue();

    $moved = MediaItem::withoutBrandScope()->findOrFail($item->id);

    // An interrupted run left the old keys behind.
    Storage::disk('media')->put("{$brandId}/legacy.png", 'stale-original');
    Storage::disk('media')->put("{$brandId}/legacy.thumb.webp", 'stale-thumb');

    expect($media->protect($item->id))->toBeTrue()
        ->and(Storage::disk('media')->exists("{$brandId}/legacy.png"))->toBeFalse()
        ->and(Storage::disk('media')->exists("{$brandId}/legacy.thumb.webp"))->toBeFalse()
        // The protected keys are untouched.
        ->and(MediaItem::withoutBrandScope()->findOrFail($item->id)->path)->toBe($moved->path)
        ->and(Storage::disk('media')->get($moved->path))->toBe('original-bytes')
        ->and($media->protect($item->id))->toBeFalse();
});

it('deletes the unclaimed protected uploads of a user and leaves every other item alone', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    $media = app(ProtectedMedia::class);
    $uploader = (string) Str::ulid();

    $otherBrandId = (string) Brand::factory()->create()->getKey();

    $upload = static function (MediaAccess $access, ?string $by, ?string $forBrand = null) use ($brandId): string {
        $path = tempnam(sys_get_temp_dir(), 'kvx');
        file_put_contents($path, platformJpegWithExif(100, 100));

        return app(ProtectedMedia::class)->store($forBrand ?? $brandId, new UploadedFile($path, 'a.jpg', 'image/jpeg', null, true), $access, $by);
    };

    $loose = $upload(MediaAccess::Protected, $uploader);
    $ownClaim = $upload(MediaAccess::Protected, $uploader);
    app(MediaLibrary::class)->recordUsage($ownClaim, 'competition', 'score_entry', (string) Str::ulid());
    $kept = $upload(MediaAccess::Protected, $uploader);
    $gallery = $upload(MediaAccess::Protected, $uploader);
    app(MediaLibrary::class)->recordUsage($gallery, 'gallery', 'image', (string) Str::ulid());
    $library = $upload(MediaAccess::Library, $uploader);
    $someoneElses = $upload(MediaAccess::Protected, (string) Str::ulid());
    // The same user's loose upload in another brand is swept too.
    $looseElsewhere = $upload(MediaAccess::Protected, $uploader, $otherBrandId);
    $loosePath = MediaItem::withoutBrandScope()->findOrFail($loose)->path;
    $asked = [];

    $deleted = $media->deleteUnclaimedUploadsBy($uploader, 'competition', function (string $id, string $itemBrandId) use ($kept, &$asked): bool {
        $asked[$id] = $itemBrandId;

        return $id === $kept;
    });

    // The callback learns each item's own brand, never the ambient one.
    ksort($asked);
    $expectedAsked = [$loose => $brandId, $ownClaim => $brandId, $kept => $brandId, $looseElsewhere => $otherBrandId];
    ksort($expectedAsked);

    expect($asked)->toBe($expectedAsked)
        ->and($deleted)->toBe(3)
        ->and(MediaItem::withoutBrandScope()->whereKey($looseElsewhere)->exists())->toBeFalse()
        ->and(MediaItem::withoutBrandScope()->whereKey($loose)->exists())->toBeFalse()
        ->and(MediaItem::withoutBrandScope()->whereKey($ownClaim)->exists())->toBeFalse()
        ->and(Storage::disk('media')->exists($loosePath))->toBeFalse()
        ->and(MediaItem::withoutBrandScope()->whereKey([$kept, $gallery, $library, $someoneElses])->count())->toBe(4)
        ->and($media->deleteUnclaimedUploadsBy($uploader, 'competition', fn (string $id): bool => $id === $kept))->toBe(0);
});
