<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Media\GalleryImageUrls;
use Konventix\Gallery\Models\Gallery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Registration\Models\Registration;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('gallery', $this->brand);
});

it('serves a restricted image only to whoever may see the gallery, privately, and 404s everyone else', function (): void {
    $registration = Registration::factory()->confirmed()->create();
    $registrant = User::factory()->create(['id' => $registration->registrant_user_id]);
    $gallery = Gallery::factory()->published()->visibility(GalleryVisibility::Event)->forEvent($registration->event_id)->create();
    $image = galleryReadyImage($gallery);

    $this->get("/gallery/media/{$image->id}/thumb")->assertNotFound();
    $this->actingAs(User::factory()->create())->get("/gallery/media/{$image->id}/thumb")->assertNotFound();
    $this->actingAs($registrant)->get("/gallery/media/{$image->id}/thumb")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp')
        ->assertHeader('Cache-Control', 'max-age=300, private');
});

it('gives members galleries to signed-in people and drafts to nobody', function (): void {
    $members = galleryReadyImage(Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create());
    $draft = galleryReadyImage(Gallery::factory()->create());

    $this->get("/gallery/media/{$members->id}/large")->assertNotFound();
    $this->actingAs(User::factory()->create())->get("/gallery/media/{$members->id}/large")->assertOk();
    $this->actingAs(User::factory()->create())->get("/gallery/media/{$draft->id}/large")->assertNotFound();
});

it('hands out the library URL for a public gallery and the gallery route otherwise', function (): void {
    $public = Gallery::factory()->published()->create();
    $restricted = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create();
    $open = galleryReadyImage($public);
    $closed = galleryReadyImage($restricted);

    expect(GalleryImageUrls::for($public, $open, 'thumb'))->toStartWith('/storage/')->toEndWith('.thumb.webp')
        ->and(GalleryImageUrls::for($restricted, $closed, 'thumb'))->toEndWith("/gallery/media/{$closed->id}/thumb");
});

it('answers 404 for another brand\'s image on this host', function (): void {
    $this->withBrand(Brand::factory()->create(['operator_id' => $this->brand->operator_id, 'slug' => 'gal-delivery-other']));
    $foreign = galleryReadyImage(Gallery::factory()->published()->create());
    $this->withBrand($this->brand);

    $this->get("/gallery/media/{$foreign->id}/thumb")->assertNotFound();
});

it('answers 404 everywhere while the module is off for the brand', function (): void {
    $image = galleryReadyImage(Gallery::factory()->published()->create());
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('gallery'));

    $this->get("/gallery/media/{$image->id}/thumb")->assertNotFound();
});

it('registers the console preview route for thumb, large and original', function (): void {
    expect(route('admin.galleries.images.preview', ['image' => '01m3z1zsasgxz6ts7xr69vzrpc', 'variant' => 'original'], false))
        ->toBe('/admin/galleries/images/01m3z1zsasgxz6ts7xr69vzrpc/original');
});
