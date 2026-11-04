<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\StoreMediaUpload;
use Konventix\Platform\Media\ThumbnailGenerator;
use Konventix\Platform\Models\MediaItem;

/**
 * #653 AP2: the responsive width variants (`w640`, `w1280`, `w1920`), the
 * `srcset` built from them and the backfill that fills them for old rows.
 */
function uploadedPicture(string $brandId, int $width, int $height): MediaItem
{
    return app(StoreMediaUpload::class)->handle(
        brandId: $brandId,
        file: UploadedFile::fake()->image('hero.png', $width, $height),
        altText: 'Hero',
        uploadedByUserId: null,
    );
}

it('cuts every width the original covers, as webp, and never upscales', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');

    $item = uploadedPicture($brand->getKey(), 1500, 600);

    expect($item->variants)->toHaveKeys(['thumb', 'w640', 'w1280'])->not->toHaveKey('w1920');

    foreach (['w640' => 640, 'w1280' => 1280] as $name => $width) {
        $bytes = (string) Storage::disk('media')->get($item->variants[$name]);
        [$w, $h] = getimagesizefromstring($bytes);

        expect($w)->toBe($width)
            ->and($h)->toBe((int) round(600 * $width / 1500))
            ->and(getimagesizefromstring($bytes)['mime'])->toBe('image/webp');
    }
});

it('gives a picture narrower than every width none of them', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');

    $item = uploadedPicture($brand->getKey(), 400, 300);

    expect($item->variants)->not->toHaveKeys(['thumb'])
        ->and(array_keys($item->variants))->not->toContain('w640', 'w1280', 'w1920');
});

it('cuts a width from an original of exactly that width', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');

    expect(uploadedPicture($brand->getKey(), 640, 320)->variants)->toHaveKeys(['thumb', 'w640']);
});

it('returns no variants for a picture that cannot fit the memory limit', function (): void {
    Storage::fake('media');
    $disk = Storage::disk('media');
    // Big enough that its decode cannot fit whatever gap there is between the
    // allocated (`true`) and the used memory of a busy test worker: the limit is
    // set off the allocated figure, which ini_set refuses to go below.
    $file = UploadedFile::fake()->image('big.png', 5000, 4000);
    $disk->put('big.png', (string) file_get_contents($file->getPathname()));

    $limit = ini_get('memory_limit');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 22 * 1024 * 1024));

    try {
        $cut = (new ThumbnailGenerator)->generate($disk, 'big.png', 'image/png');
    } finally {
        ini_set('memory_limit', $limit);
    }

    expect($cut)->toBe([]);
});

it('builds a srcset from the variants a public item carries, narrowest first', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');

    $item = uploadedPicture($brand->getKey(), 1500, 600);
    $srcset = app(MediaLibrary::class)->srcsetFor($item->getKey(), absolute: false);

    $urls = fn (string $variant): string => app(MediaLibrary::class)->urlFor($item->getKey(), $variant, absolute: false);

    expect($srcset)->toBe(sprintf('%s 480w, %s 640w, %s 1280w', $urls('thumb'), $urls('w640'), $urls('w1280')));
});

it('has no srcset for an unknown id, an item without variants or protected media', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');
    $library = app(MediaLibrary::class);

    $small = uploadedPicture($brand->getKey(), 100, 100);
    $big = uploadedPicture($brand->getKey(), 1500, 600);

    expect($library->srcsetFor('01hnotanitem'))->toBeNull()
        ->and($library->srcsetFor($small->getKey()))->toBeNull();

    // Protected (gallery) media is never linked, exactly like urlFor().
    $big->forceFill(['access' => MediaAccess::Protected])->save();

    expect($library->srcsetFor($big->getKey()))->toBeNull()
        ->and($library->urlFor($big->getKey(), 'w640'))->toBeNull();
});

it('skips a variant the item lacks (not yet backfilled)', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');

    $item = uploadedPicture($brand->getKey(), 1500, 600);
    $item->forceFill(['variants' => ['thumb' => $item->variants['thumb']]])->save();

    expect(app(MediaLibrary::class)->srcsetFor($item->getKey(), absolute: false))
        ->toBe(app(MediaLibrary::class)->urlFor($item->getKey(), 'thumb', absolute: false).' 480w');
});

it('backfills the width set for a row uploaded before it, and a re-run writes nothing', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');

    $item = uploadedPicture($brand->getKey(), 2000, 800);
    foreach (['w640', 'w1280', 'w1920'] as $name) {
        Storage::disk('media')->delete($item->variants[$name]);
    }
    $item->forceFill(['variants' => ['thumb' => $item->variants['thumb']], 'variants_generated_at' => now()->subMonth()])->save();

    $this->artisan('media:regenerate-variants', ['--only' => ['w640,w1280,w1920']])->assertSuccessful();

    $item->refresh();
    expect($item->variants)->toHaveKeys(['thumb', 'w640', 'w1280', 'w1920']);
    Storage::disk('media')->assertExists($item->variants['w1920']);

    // The same backfill again, a few seconds later, so a rewrite would show in
    // the stamp: the row is complete for these widths and must be left alone.
    // (A bare re-run would rightly cut the `ticket_banner` this fixture lacks.)
    $stamp = $item->variants_generated_at;
    $this->travel(5)->seconds();
    $this->artisan('media:regenerate-variants', ['--only' => ['w640,w1280,w1920']])->assertSuccessful();

    expect($item->refresh()->variants_generated_at->equalTo($stamp))->toBeTrue();
});
