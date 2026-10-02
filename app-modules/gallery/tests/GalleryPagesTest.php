<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('gallery', $this->brand);
});

it('lists the galleries the viewer may see, newest first', function (): void {
    Gallery::factory()->published()->create(['name' => 'Old', 'slug' => 'old', 'published_at' => now()->subYear()]);
    Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['name' => 'Members', 'slug' => 'members']);
    Gallery::factory()->create(['name' => 'Draft', 'slug' => 'draft']);
    Gallery::factory()->published()->create(['name' => 'New', 'slug' => 'new']);

    $this->get('/gallery')->assertOk()->assertInertia(fn ($page) => $page
        ->component('gallery/Index')
        ->where('galleries', fn ($tiles) => collect($tiles)->pluck('name')->all() === ['New', 'Old']));

    $this->actingAs(User::factory()->create())->get('/gallery')->assertInertia(fn ($page) => $page
        ->where('galleries', fn ($tiles) => collect($tiles)->pluck('name')->sort()->values()->all() === ['Members', 'New', 'Old']));
});

it('renders a gallery with its first grid page and 404s drafts, hidden and foreign galleries', function (): void {
    $gallery = Gallery::factory()->published()->create(['slug' => 'summer']);
    $first = galleryReadyImage($gallery, ['caption' => 'Finals']);
    galleryReadyImage($gallery);
    GalleryImage::factory()->create(['gallery_id' => $gallery->id]); // pending: never shown

    $this->get('/gallery/summer')->assertOk()->assertInertia(fn ($page) => $page
        ->component('gallery/Show')
        ->where('gallery.imageCount', 2)
        ->has('images.images', 2)
        ->where('images.images.0.id', $first->id)
        ->where('images.images.0.alt', 'Finals')
        ->where('images.images.1.alt', __('Image :n of :total', ['n' => 2, 'total' => 2]))
        ->where('expanded', null));

    Gallery::factory()->create(['slug' => 'draft']);
    Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['slug' => 'closed']);
    $this->get('/gallery/draft')->assertNotFound();
    $this->get('/gallery/closed')->assertNotFound();

    $this->withBrand(Brand::factory()->create(['operator_id' => $this->brand->operator_id, 'slug' => 'gal-pages-other']));
    Gallery::factory()->published()->create(['slug' => 'foreign']);
    $this->withBrand($this->brand);
    $this->get('/gallery/foreign')->assertNotFound();
});

it('server-renders a direct image URL with the panel open, its neighbours and its interactions', function (): void {
    $gallery = Gallery::factory()->published()->create(['slug' => 'summer']);
    [$a, $b, $c] = [galleryReadyImage($gallery), galleryReadyImage($gallery), galleryReadyImage($gallery)];

    $this->get("/gallery/summer/{$b->id}")->assertOk()->assertInertia(fn ($page) => $page
        ->component('gallery/Show')
        ->where('expanded.image.id', $b->id)
        ->where('expanded.image.position', 2)
        ->where('expanded.total', 3)
        ->where('expanded.previousId', $a->id)
        ->where('expanded.nextId', $c->id)
        ->where('expanded.interactions.module', 'gallery')
        ->where('expanded.interactions.comments.mode', 'open'));

    $this->get('/gallery/summer/01K00000000000000000000000')->assertNotFound();
});

it('grows the first page so a deep-linked image is in the grid', function (): void {
    $gallery = Gallery::factory()->published()->create(['slug' => 'big']);
    $images = collect(range(1, 70))->map(fn () => GalleryImage::factory()->ready()->create(['gallery_id' => $gallery->id]));
    $deep = $images->sortBy(fn (GalleryImage $image) => [$image->sort_key, $image->id])->values()[65];

    $this->get("/gallery/big/{$deep->id}")->assertInertia(fn ($page) => $page
        ->has('images.images', 70)->where('images.nextCursor', null)
        ->where('expanded.image.position', 66));

    $this->get('/gallery/big')->assertInertia(fn ($page) => $page->has('images.images', 60)->whereNot('images.nextCursor', null));
});

it('pages the grid by cursor as JSON', function (): void {
    $gallery = Gallery::factory()->published()->create(['slug' => 'big']);
    collect(range(1, 65))->each(fn () => GalleryImage::factory()->ready()->create(['gallery_id' => $gallery->id]));
    $cursor = $this->get('/gallery/big')->viewData('page')['props']['images']['nextCursor'];

    $this->getJson("/gallery/big/images?cursor={$cursor}")->assertOk()
        ->assertJsonCount(5, 'images')
        ->assertJsonPath('images.0.position', 61)
        ->assertJsonPath('nextCursor', null);
});

it('sets Open Graph tags for public galleries only', function (): void {
    $public = Gallery::factory()->published()->create(['slug' => 'open', 'name' => 'Open']);
    $image = galleryReadyImage($public);
    $members = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['slug' => 'closed']);
    $hidden = galleryReadyImage($members);

    $this->get("/gallery/open/{$image->id}")->assertInertia(fn ($page) => $page
        ->where('openGraph.title', 'Open')
        ->where('openGraph.image', fn (string $url) => str_contains($url, '/storage/') && ! str_contains($url, '/gallery/media/')));
    $this->actingAs(User::factory()->create())->get("/gallery/closed/{$hidden->id}")->assertInertia(fn ($page) => $page->where('openGraph', null));
});
