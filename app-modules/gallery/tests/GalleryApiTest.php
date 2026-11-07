<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * Gallery metadata through the token API (#685): the console's Queries and
 * Actions behind `/v1`. Helper names are prefixed `galleryApi`.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

/**
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand}
 */
function galleryApiWorld(?array $permissions = null): array
{
    $permissions ??= array_map(static fn (Permission $case): string => $case->value, Permission::cases());
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('gallery', $brand);

    return ['secret' => $secret, 'brand' => $brand];
}

/** @return list<string> */
function galleryApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'gallery.%')->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

/** @return array<string, mixed> */
function galleryApiBody(array $overrides = []): array
{
    return ['name' => 'Opening night', 'slug' => 'opening-night', 'description' => null, 'eventId' => null, 'visibility' => 'public', 'commentMode' => 'open', 'coverImageId' => null, ...$overrides];
}

/** @return array<string, mixed> */
function galleryApiSnapshot(): array
{
    return [
        'galleries' => Gallery::withoutBrandScope()->orderBy('id')->get()->toArray(),
        'images' => GalleryImage::withoutBrandScope()->orderBy('id')->get()->toArray(),
        'media' => DB::table('media_items')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        'audit' => DB::table('audit_log_entries')->where('action', 'like', 'gallery.%')->count(),
    ];
}

it('creates a draft gallery, lists and shows it, and audits the token', function (): void {
    ['secret' => $secret] = galleryApiWorld();
    $headers = apiHeaders($secret);

    $id = $this->postJson(apiUrl('brands/sxlan/galleries'), galleryApiBody(), $headers)
        ->assertCreated()->assertJsonPath('data.state', 'draft')->assertJsonPath('data.imageCount', 0)->json('data.id');

    $this->getJson(apiUrl('brands/sxlan/galleries'), $headers)->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $id);
    $this->getJson(apiUrl('brands/sxlan/galleries?state=published'), $headers)->assertOk()->assertJsonPath('meta.count', 0);
    $this->getJson(apiUrl("brands/sxlan/galleries/{$id}"), $headers)->assertOk()->assertJsonPath('data.slug', 'opening-night');

    $entry = DB::table('audit_log_entries')->where('action', 'gallery.gallery-created')->sole();
    expect($entry->subject_id)->toBe($id)->and($entry->actor_type)->toBe('api_token');

    $this->postJson(apiUrl('brands/sxlan/galleries'), galleryApiBody(), $headers)->assertStatus(422)->assertJsonValidationErrors('slug');
    $this->postJson(apiUrl('brands/sxlan/galleries'), galleryApiBody(['slug' => 'x', 'visibility' => 'event']), $headers)->assertStatus(422)->assertJsonValidationErrors('eventId');
});

it('updates, publishes and unpublishes a gallery, and refuses publishing without a processed image', function (): void {
    ['secret' => $secret, 'brand' => $brand] = galleryApiWorld();
    $headers = apiHeaders($secret);
    $gallery = Gallery::factory()->create();

    $this->putJson(apiUrl("brands/sxlan/galleries/{$gallery->id}"), galleryApiBody(['name' => 'Renamed', 'slug' => 'renamed']), $headers)
        ->assertOk()->assertJsonPath('data.name', 'Renamed');

    $this->postJson(apiUrl("brands/sxlan/galleries/{$gallery->id}:publish"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('publish');

    galleryReadyImage($gallery);
    $this->postJson(apiUrl("brands/sxlan/galleries/{$gallery->id}:publish"), [], $headers)->assertOk()->assertJsonPath('data.state', 'published')->assertJsonPath('data.imageCount', 1);
    $this->postJson(apiUrl("brands/sxlan/galleries/{$gallery->id}:unpublish"), [], $headers)->assertOk()->assertJsonPath('data.state', 'draft');

    expect(galleryApiAudited())->toBe(['gallery.gallery-updated', 'gallery.gallery-published', 'gallery.gallery-unpublished']);
});

it('lists images as metadata only, records the read as personal data, and edits caption and alt text', function (): void {
    ['secret' => $secret] = galleryApiWorld();
    $headers = apiHeaders($secret);
    $gallery = Gallery::factory()->create();
    $image = galleryReadyImage($gallery);

    $body = $this->getJson(apiUrl("brands/sxlan/galleries/{$gallery->id}/images"), $headers)->assertOk()->assertJsonPath('data.0.id', $image->id)->json();
    expect(json_encode($body))->not->toContain('media_item_id')->not->toContain('mediaItemId')->not->toContain('Url');
    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(1);

    $url = apiUrl("brands/sxlan/galleries/{$gallery->id}/images/{$image->id}");
    $this->putJson($url, ['caption' => '  Anna on stage ', 'altText' => null], $headers)->assertOk()->assertJsonPath('data.caption', 'Anna on stage')->assertJsonPath('data.altText', null);
    $this->putJson($url, ['caption' => 'x'], $headers)->assertStatus(422)->assertJsonValidationErrors('altText');

    expect(galleryApiAudited())->toBe(['gallery.image-updated']);
});

it('reorders images and refuses one that is not in the gallery', function (): void {
    ['secret' => $secret] = galleryApiWorld();
    $headers = apiHeaders($secret);
    $gallery = Gallery::factory()->create();
    [$a, $b] = [galleryReadyImage($gallery), galleryReadyImage($gallery)];
    $other = Gallery::factory()->create();
    $foreign = galleryReadyImage($other);

    $this->putJson(apiUrl("brands/sxlan/galleries/{$gallery->id}/images/order"), ['imageIds' => [$b->id, $a->id]], $headers)->assertOk()->assertJsonPath('data.count', 2);
    $this->getJson(apiUrl("brands/sxlan/galleries/{$gallery->id}/images"), $headers)->assertJsonPath('data.0.id', $b->id)->assertJsonPath('data.1.id', $a->id);

    $this->putJson(apiUrl("brands/sxlan/galleries/{$gallery->id}/images/order"), ['imageIds' => [$foreign->id]], $headers)->assertStatus(422)->assertJsonValidationErrors('imageIds');
    $this->putJson(apiUrl("brands/sxlan/galleries/{$gallery->id}/images/order"), ['imageIds' => []], $headers)->assertStatus(422);
});

it('moves images to another gallery of the brand and never to another brand\'s', function (): void {
    ['secret' => $secret, 'brand' => $brand] = galleryApiWorld();
    $headers = apiHeaders($secret);
    $from = Gallery::factory()->create();
    $to = Gallery::factory()->create();
    $image = galleryReadyImage($from);

    $theirs = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($theirs);
    $this->activateModule('gallery', $theirs);
    $foreign = Gallery::factory()->create();
    app(BrandContext::class)->set($brand);

    $this->postJson(apiUrl("brands/sxlan/galleries/{$from->id}/images:move"), ['targetGalleryId' => $foreign->id, 'imageIds' => [$image->id]], $headers)->assertNotFound();
    expect($image->fresh()->gallery_id)->toBe($from->id);

    $this->postJson(apiUrl("brands/sxlan/galleries/{$from->id}/images:move"), ['targetGalleryId' => $to->id, 'imageIds' => [$image->id]], $headers)->assertOk()->assertJsonPath('data.count', 1);
    expect($image->fresh()->gallery_id)->toBe($to->id)
        ->and(galleryApiAudited())->toBe(['gallery.images-moved']);
});

it('removes images for good, and a dry run leaves rows and files alone', function (): void {
    ['secret' => $secret] = galleryApiWorld();
    $headers = apiHeaders($secret);
    $gallery = Gallery::factory()->create();
    $image = galleryReadyImage($gallery);
    $path = DB::table('media_items')->where('id', $image->media_item_id)->value('path');
    $disk = Storage::disk('media');
    $url = apiUrl("brands/sxlan/galleries/{$gallery->id}/images:remove");
    $before = galleryApiSnapshot();

    $this->postJson($url.'?dryRun=true', ['imageIds' => [$image->id]], $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.count', 1);
    expect(galleryApiSnapshot())->toBe($before)
        ->and($disk->allFiles())->not->toBe([]);
    $files = $disk->allFiles();

    $this->postJson($url, ['imageIds' => [$image->id]], $headers)->assertOk()->assertJsonPath('data.count', 1);
    expect(GalleryImage::withoutBrandScope()->count())->toBe(0)
        ->and($disk->allFiles())->not->toBe($files)
        ->and(galleryApiAudited())->toBe(['gallery.images-removed']);
});

it('deletes a gallery with its images, and a dry run deletes nothing', function (): void {
    ['secret' => $secret] = galleryApiWorld();
    $headers = apiHeaders($secret);
    $gallery = Gallery::factory()->create();
    galleryReadyImage($gallery);
    $before = galleryApiSnapshot();
    $files = Storage::disk('media')->allFiles();

    $this->deleteJson(apiUrl("brands/sxlan/galleries/{$gallery->id}?dryRun=true"), [], $headers)->assertNoContent();
    expect(galleryApiSnapshot())->toBe($before)->and(Storage::disk('media')->allFiles())->toBe($files);

    $this->deleteJson(apiUrl("brands/sxlan/galleries/{$gallery->id}"), [], $headers)->assertNoContent();
    expect(Gallery::withoutBrandScope()->count())->toBe(0)->and(galleryApiAudited())->toContain('gallery.gallery-deleted', 'gallery.images-removed');
});

it('refuses every call without the capability, and changes nothing', function (): void {
    ['secret' => $secret] = galleryApiWorld(['platform.view-media']);
    $headers = apiHeaders($secret);
    $gallery = Gallery::factory()->published()->create();
    $image = galleryReadyImage($gallery);
    $before = galleryApiSnapshot();
    $base = "brands/sxlan/galleries/{$gallery->id}";

    $this->getJson(apiUrl('brands/sxlan/galleries'), $headers)->assertForbidden();
    $this->getJson(apiUrl($base), $headers)->assertForbidden();
    $this->getJson(apiUrl("{$base}/images"), $headers)->assertForbidden();
    $this->postJson(apiUrl('brands/sxlan/galleries'), galleryApiBody(), $headers)->assertForbidden();
    $this->putJson(apiUrl($base), galleryApiBody(), $headers)->assertForbidden();
    $this->deleteJson(apiUrl($base), [], $headers)->assertForbidden();
    $this->postJson(apiUrl("{$base}:unpublish"), [], $headers)->assertForbidden();
    $this->putJson(apiUrl("{$base}/images/{$image->id}"), ['caption' => null, 'altText' => null], $headers)->assertForbidden();
    $this->putJson(apiUrl("{$base}/images/order"), ['imageIds' => [$image->id]], $headers)->assertForbidden();
    $this->postJson(apiUrl("{$base}/images:remove"), ['imageIds' => [$image->id]], $headers)->assertForbidden();

    expect(galleryApiSnapshot())->toBe($before);
});

it('answers 404 for another brand\'s gallery and image, and 403 for a brand with Gallery off', function (): void {
    ['secret' => $secret, 'brand' => $brand] = galleryApiWorld();
    $headers = apiHeaders($secret);
    $mine = Gallery::factory()->create();
    $mineImage = galleryReadyImage($mine);

    $theirs = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($theirs);
    $this->activateModule('gallery', $theirs);
    $foreign = Gallery::factory()->published()->create();
    $foreignImage = galleryReadyImage($foreign);
    app(BrandContext::class)->set($brand);
    $before = galleryApiSnapshot();
    $base = "brands/sxlan/galleries/{$foreign->id}";

    $this->getJson(apiUrl($base), $headers)->assertNotFound();
    $this->getJson(apiUrl("{$base}/images"), $headers)->assertNotFound();
    $this->putJson(apiUrl($base), galleryApiBody(), $headers)->assertNotFound();
    $this->deleteJson(apiUrl($base), [], $headers)->assertNotFound();
    $this->postJson(apiUrl("{$base}:unpublish"), [], $headers)->assertNotFound();
    $this->postJson(apiUrl("{$base}/images:remove"), ['imageIds' => [$foreignImage->id]], $headers)->assertNotFound();
    // An image of the brand's own other gallery is unknown below this one.
    $this->putJson(apiUrl("brands/sxlan/galleries/{$mine->id}/images/{$foreignImage->id}"), ['caption' => 'x', 'altText' => null], $headers)->assertNotFound();
    expect(galleryApiSnapshot())->toBe($before);

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('gallery'));
    $this->getJson(apiUrl('brands/sxlan/galleries'), $headers)->assertForbidden();
    $this->postJson(apiUrl("brands/sxlan/galleries/{$mine->id}/images:remove"), ['imageIds' => [$mineImage->id]], $headers)->assertForbidden();
    expect(GalleryImage::withoutBrandScope()->whereKey($mineImage->id)->exists())->toBeTrue();
});
