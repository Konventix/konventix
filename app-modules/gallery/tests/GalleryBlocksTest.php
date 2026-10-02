<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Gallery\Blocks\GalleriesBlock;
use Konventix\Gallery\Blocks\GallerySliderBlock;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Identity\Models\User;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('gallery', $this->brand);
});

it('shows picked galleries the viewer may see, in the picked order, with five thumbnails each', function (): void {
    $a = Gallery::factory()->published()->create(['name' => 'A', 'slug' => 'a']);
    $b = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['name' => 'B', 'slug' => 'b']);
    collect(range(1, 7))->each(fn () => galleryReadyImage($a));

    $guest = (new GalleriesBlock)->resolve(['mode' => 'pick', 'galleryIds' => [$b->id, $a->id], 'latest' => 3, 'eventId' => null]);

    expect(collect($guest['galleries'])->pluck('name')->all())->toBe(['A'])
        ->and($guest['galleries'][0]['thumbs'])->toHaveCount(5)
        ->and($guest['galleries'][0]['url'])->toEndWith('/gallery/a');

    $this->actingAs(User::factory()->create());
    $member = (new GalleriesBlock)->resolve(['mode' => 'pick', 'galleryIds' => [$b->id, $a->id], 'latest' => 3, 'eventId' => null]);

    expect(collect($member['galleries'])->pluck('name')->all())->toBe(['B', 'A']);
});

it('shows the latest galleries, optionally of one event, and nothing when none is visible', function (): void {
    Gallery::factory()->published()->create(['name' => 'Old', 'slug' => 'old', 'published_at' => now()->subMonth()]);
    Gallery::factory()->published()->forEvent('01K00000000000000000000000')->create(['name' => 'Event', 'slug' => 'event']);
    Gallery::factory()->published()->create(['name' => 'New', 'slug' => 'new']);

    expect(collect((new GalleriesBlock)->resolve(['mode' => 'latest', 'galleryIds' => [], 'latest' => 2, 'eventId' => null])['galleries'])->pluck('name')->all())->toBe(['New', 'Event'])
        ->and(collect((new GalleriesBlock)->resolve(['mode' => 'latest', 'galleryIds' => [], 'latest' => 12, 'eventId' => '01K00000000000000000000000'])['galleries'])->pluck('name')->all())->toBe(['Event'])
        ->and((new GalleriesBlock)->resolve(['mode' => 'pick', 'galleryIds' => ['01K00000000000000000000001'], 'latest' => 3, 'eventId' => null])['galleries'])->toBe([]);
});

it('never puts a restricted image\'s library URL into a block', function (): void {
    $members = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['slug' => 'members']);
    $image = galleryReadyImage($members);
    $this->actingAs(User::factory()->create());

    $thumbs = (new GalleriesBlock)->resolve(['mode' => 'pick', 'galleryIds' => [$members->id], 'latest' => 3, 'eventId' => null])['galleries'][0]['thumbs'];

    expect($thumbs[0]['url'])->toEndWith("/gallery/media/{$image->id}/thumb");
});

it('normalises a hand-edited payload instead of failing the page', function (): void {
    expect((new GalleriesBlock)->resolve(['mode' => 'bogus', 'latest' => 99]))->toBe(['galleries' => []]);
});

it('answers the block editor an empty list for a brand out of scope and the choices for one in scope', function (): void {
    [$operator, $editor] = galleryConsole($this->brand);
    $admin = "http://{$operator->admin_host}/admin";
    Gallery::factory()->published()->create(['name' => 'Beta', 'slug' => 'beta']);
    Gallery::factory()->create(['name' => 'Alpha', 'slug' => 'alpha']);

    $this->actingAs($editor)->getJson("{$admin}/galleries/choices?brand={$this->brand->getKey()}")
        ->assertOk()
        ->assertJsonPath('0.name', 'Alpha')
        ->assertJsonPath('0.state', 'draft')
        ->assertJsonPath('1.visibility', 'public');

    $this->actingAs($editor)->getJson("{$admin}/galleries/choices?brand=01K00000000000000000000009")
        ->assertOk()->assertExactJson([]);
});

it('resolves a slider of a visible gallery and hides it otherwise', function (): void {
    $gallery = Gallery::factory()->published()->create(['name' => 'Summer', 'slug' => 'summer']);
    galleryReadyImage($gallery, ['caption' => 'Finals']);
    $members = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['slug' => 'members']);
    galleryReadyImage($members);
    $block = new GallerySliderBlock;
    $data = ['autoplay' => true, 'intervalSeconds' => 40, 'showCaptions' => true, 'showGalleryLink' => true];

    $shown = $block->resolve(['galleryId' => $gallery->id, ...$data]);

    expect($shown['found'])->toBeTrue()
        ->and($shown['intervalSeconds'])->toBe(20)
        ->and($shown['slides'][0]['caption'])->toBe('Finals')
        ->and($shown['galleryUrl'])->toEndWith('/gallery/summer')
        ->and($block->resolve(['galleryId' => $members->id, ...$data])['found'])->toBeFalse();
});

it('caps a slider at sixty slides and passes the option flags through', function (): void {
    $gallery = Gallery::factory()->published()->create(['slug' => 'big']);
    GalleryImage::factory()->ready()->count(62)->create(['gallery_id' => $gallery->id, 'storage_epoch' => $gallery->storage_epoch]);

    $shown = (new GallerySliderBlock)->resolve(['galleryId' => $gallery->id, 'autoplay' => true, 'intervalSeconds' => 'soon', 'showCaptions' => false, 'showGalleryLink' => false]);

    expect($shown['slides'])->toHaveCount(60)
        ->and($shown['intervalSeconds'])->toBe(6)
        ->and($shown['autoplay'])->toBeTrue()
        ->and($shown['showCaptions'])->toBeFalse()
        ->and($shown['showGalleryLink'])->toBeFalse();
});

it('renders no slider for a gallery without ready images', function (): void {
    $gallery = Gallery::factory()->published()->create(['slug' => 'empty']);

    expect((new GallerySliderBlock)->resolve(['galleryId' => $gallery->id])['found'])->toBeFalse();
});
