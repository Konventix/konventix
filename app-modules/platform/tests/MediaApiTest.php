<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\StoreMediaUpload;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;

/**
 * A brand's media library through the token API (#664): the console library
 * list's own Query (`platform.view-media`), read only, so a client can choose
 * a file by id. Helper names are prefixed `platformMediaApi`.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

function platformMediaApiUpload(Brand $brand, UploadedFile $file): MediaItem
{
    return app(StoreMediaUpload::class)->handle(brandId: (string) $brand->getKey(), file: $file, altText: 'Alt text', uploadedByUserId: null);
}

/** @return array{secret: string, brand: Brand} */
function platformMediaApiWorld(array $permissions = ['platform.view-media']): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);

    return ['secret' => $secret, 'brand' => $brand];
}

it('lists the brand\'s library files with what is needed to choose one, and no storage detail', function (): void {
    ['secret' => $secret, 'brand' => $brand] = platformMediaApiWorld();
    $wide = platformMediaApiUpload($brand, UploadedFile::fake()->image('wide.png', 400, 200));
    $tall = platformMediaApiUpload($brand, UploadedFile::fake()->image('tall.png', 200, 400));

    $response = $this->getJson(apiUrl('brands/sxlan/media'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 2);

    // Newest first.
    $response->assertJsonPath('data.0.id', $tall->getKey())
        ->assertJsonPath('data.0.name', 'tall.png')
        ->assertJsonPath('data.0.mimeType', 'image/png')
        ->assertJsonPath('data.0.width', 200)
        ->assertJsonPath('data.0.height', 400)
        ->assertJsonPath('data.0.landscape', false)
        ->assertJsonPath('data.0.altText', 'Alt text')
        ->assertJsonPath('data.1.id', $wide->getKey())
        ->assertJsonPath('data.1.landscape', true);

    // The doorway keeps disks, paths and other brands' ids inside Platform.
    $keys = array_keys($response->json('data.0'));
    expect($keys)->not->toContain('path', 'disk', 'brandId', 'brand_id', 'variants', 'url')
        ->and($response->getContent())->not->toContain($wide->path)->not->toContain('media/');
});

it('lists only the brand\'s own library: not another brand\'s files, not protected or gallery files', function (): void {
    ['secret' => $secret, 'brand' => $brand] = platformMediaApiWorld();
    $mine = platformMediaApiUpload($brand, UploadedFile::fake()->image('mine.png', 400, 200));

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    $foreign = platformMediaApiUpload($other, UploadedFile::fake()->image('foreign.png', 400, 200));

    $protected = platformMediaApiUpload($brand, UploadedFile::fake()->image('proof.png', 400, 200));
    $protected->forceFill(['access' => MediaAccess::Protected])->save();

    $headers = apiHeaders($secret);

    $ids = collect($this->getJson(apiUrl('brands/sxlan/media'), $headers)->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toBe([$mine->getKey()]);

    // Searching for the other brand's file name finds nothing either.
    $this->getJson(apiUrl('brands/sxlan/media?search=foreign'), $headers)->assertOk()->assertJsonPath('meta.count', 0);
    // Their library is theirs, reached through their own path.
    $this->getJson(apiUrl('brands/other/media'), $headers)->assertOk()->assertJsonPath('data.0.id', $foreign->getKey());
    // A brand outside the token's operator does not exist.
    $this->getJson(apiUrl('brands/nope/media'), $headers)->assertNotFound();
});

it('filters to pictures, searches by file name and pages', function (): void {
    ['secret' => $secret, 'brand' => $brand] = platformMediaApiWorld();
    platformMediaApiUpload($brand, UploadedFile::fake()->image('logo-a.png', 400, 200));
    platformMediaApiUpload($brand, UploadedFile::fake()->image('logo-b.png', 400, 200));
    $pdf = platformMediaApiUpload($brand, UploadedFile::fake()->create('rules.pdf', 20, 'application/pdf'));
    $headers = apiHeaders($secret);

    $all = $this->getJson(apiUrl('brands/sxlan/media'), $headers)->assertOk()->assertJsonPath('meta.count', 3);
    $pdfRow = collect($all->json('data'))->firstWhere('id', $pdf->getKey());
    expect($pdfRow['width'])->toBeNull()->and($pdfRow['landscape'])->toBeNull();

    $this->getJson(apiUrl('brands/sxlan/media?type=image'), $headers)->assertOk()->assertJsonPath('meta.count', 2);
    $this->getJson(apiUrl('brands/sxlan/media?type=video'), $headers)->assertStatus(422);
    $this->getJson(apiUrl('brands/sxlan/media?search=logo-b'), $headers)->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.name', 'logo-b.png');

    $page = $this->getJson(apiUrl('brands/sxlan/media?limit=2'), $headers)->assertOk()->assertJsonPath('meta.count', 2);
    expect($page->json('links.next'))->not->toBeNull();
});

it('answers a file whose bytes cannot be measured with null dimensions, not an error', function (): void {
    ['secret' => $secret, 'brand' => $brand] = platformMediaApiWorld();
    $broken = MediaItem::factory()->create(['path' => 'brand/gone.png']);

    $this->getJson(apiUrl('brands/sxlan/media'), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.0.id', $broken->getKey())
        ->assertJsonPath('data.0.width', null)
        ->assertJsonPath('data.0.landscape', null);
});

it('refuses a token without view-media', function (): void {
    ['secret' => $secret, 'brand' => $brand] = platformMediaApiWorld(['platform.view-brands']);
    platformMediaApiUpload($brand, UploadedFile::fake()->image('wide.png', 400, 200));

    $this->getJson(apiUrl('brands/sxlan/media'), apiHeaders($secret))->assertForbidden()->assertJsonPath('code', 'forbidden');
});
