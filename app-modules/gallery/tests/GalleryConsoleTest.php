<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('gallery', $this->brand);
    [$this->operator, $this->editor] = galleryConsole($this->brand);
    $this->admin = "http://{$this->operator->admin_host}/admin";
});

it('lists the brand\'s galleries with image count and open reports', function (): void {
    $gallery = Gallery::factory()->published()->create(['name' => 'Summer LAN']);
    galleryReadyImage($gallery);

    $this->actingAs($this->editor)->get("{$this->admin}/galleries?brand={$this->brand->getKey()}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/galleries/Index')
            ->where('galleries.data.0.name', 'Summer LAN')
            ->where('galleries.data.0.imageCount', 1)
            ->where('galleries.data.0.openReports', 0)
            ->where('canModerate', false));
});

it('creates, edits and publishes a gallery through the console', function (): void {
    $this->actingAs($this->editor)->post("{$this->admin}/galleries", [
        'brand_id' => $this->brand->getKey(),
        'name' => 'Winter LAN', 'slug' => 'winter-lan', 'description' => null, 'eventId' => null,
        'visibility' => 'public', 'commentMode' => 'premoderated', 'coverImageId' => null,
    ])->assertRedirect();

    $gallery = Gallery::withoutBrandScope()->where('slug', 'winter-lan')->firstOrFail();

    $this->actingAs($this->editor)->post("{$this->admin}/galleries/{$gallery->id}/publish")->assertSessionHasErrors('publish');

    $this->withBrand($this->brand);
    galleryReadyImage($gallery);

    $this->actingAs($this->editor)->post("{$this->admin}/galleries/{$gallery->id}/publish")->assertRedirect();

    expect($gallery->refresh()->state->value)->toBe('published');
});

it('answers a refused master-data write on the field it belongs to', function (): void {
    Gallery::factory()->create(['slug' => 'taken']);

    $this->actingAs($this->editor)->post("{$this->admin}/galleries", [
        'brand_id' => $this->brand->getKey(),
        'name' => 'Another', 'slug' => 'taken', 'description' => null, 'eventId' => null,
        'visibility' => 'public', 'commentMode' => 'open', 'coverImageId' => null,
    ])->assertSessionHasErrors('slug');
});

it('reorders, captions and removes images and lists them as JSON', function (): void {
    $gallery = Gallery::factory()->create();
    [$a, $b] = [galleryReadyImage($gallery), galleryReadyImage($gallery)];

    $this->actingAs($this->editor)->put("{$this->admin}/galleries/{$gallery->id}/images/order", ['ids' => [$b->id, $a->id]])->assertRedirect();
    $this->actingAs($this->editor)->patch("{$this->admin}/galleries/{$gallery->id}/images/{$a->id}", ['caption' => 'Finals', 'alt_text' => 'Two teams on stage'])->assertRedirect();

    $this->actingAs($this->editor)->getJson("{$this->admin}/galleries/{$gallery->id}/images")
        ->assertOk()
        ->assertJsonPath('0.id', $b->id)
        ->assertJsonPath('1.caption', 'Finals');

    $this->actingAs($this->editor)->post("{$this->admin}/galleries/{$gallery->id}/images/remove", ['ids' => [$b->id]])->assertRedirect();

    expect(GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->pluck('caption')->all())->toBe(['Finals']);
});

it('moves images to another gallery of the brand', function (): void {
    $from = Gallery::factory()->create();
    $to = Gallery::factory()->create();
    $image = galleryReadyImage($from);

    $this->actingAs($this->editor)->post("{$this->admin}/galleries/{$from->id}/images/move", ['ids' => [$image->id], 'target' => $to->id])->assertRedirect();

    expect($image->refresh()->gallery_id)->toBe($to->id);
});

it('answers 404 for a gallery of another operator', function (): void {
    $foreign = Gallery::factory()->create();
    // Of another operator for real: the factory's default reuses this one.
    $foreign->forceFill(['brand_id' => Brand::factory()->create(['operator_id' => Operator::factory()])->getKey()])->save();

    // A plain 404, never the "module not enabled" page (#420): the hint
    // would confirm that the row exists.
    $this->actingAs($this->editor)->get("{$this->admin}/galleries/{$foreign->id}/edit")->assertNotFound()->assertDontSee('ModuleInactive');
    $this->actingAs($this->editor)->getJson("{$this->admin}/galleries/{$foreign->id}/images")->assertNotFound();
    $this->actingAs($this->editor)->get("{$this->admin}/galleries/01J0000000000000000000NONE/edit")->assertNotFound()->assertDontSee('ModuleInactive');
});

it('keeps the console to users with the gallery capability', function (): void {
    [, $other] = galleryConsole($this->brand, ['platform.access-admin']);

    $this->actingAs($other)->get("{$this->admin}/galleries")->assertForbidden();
});

it('renders the edit page with the gallery\'s images in grid order and offers moderation only to moderators', function (): void {
    $gallery = Gallery::factory()->create();
    $image = galleryReadyImage($gallery);

    $this->actingAs($this->editor)->get("{$this->admin}/galleries/{$gallery->id}/edit")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/galleries/Edit')
            ->where('gallery.images.0.id', $image->id)
            ->where('canModerate', false));

    [, $moderator] = galleryConsole($this->brand, ['platform.access-admin', 'gallery.manage-galleries', 'platform.moderate-interactions']);

    $this->actingAs($moderator)->get("{$this->admin}/galleries/{$gallery->id}/edit")
        ->assertInertia(fn ($page) => $page->where('canModerate', true));
});

it('answers 404 with the "module not enabled" page when the brand has the Gallery module off', function (): void {
    $gallery = Gallery::factory()->create();
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('gallery'));

    $this->actingAs($this->editor)->get("{$this->admin}/galleries/{$gallery->id}/edit")
        ->assertNotFound()
        ->assertInertia(fn ($page) => $page->component('admin/ModuleInactive')->where('module', 'gallery'));
    $this->app->forgetScopedInstances();
    $this->actingAs($this->editor)->get("{$this->admin}/galleries")
        ->assertNotFound()
        ->assertInertia(fn ($page) => $page
            ->component('admin/ModuleInactive')
            ->where('module', 'gallery')
            ->where('moduleLabel', 'Gallery')
            // No module-activation capability, no settings link (#420).
            ->where('settingsUrl', null));
    $this->getJson("{$this->admin}/galleries/{$gallery->id}/images")->assertNotFound();
});

it('links the selected brand\'s module settings for an account that may switch modules on', function (): void {
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('gallery'));
    [, $manager] = galleryConsole($this->brand, ['platform.access-admin', 'gallery.manage-galleries', 'platform.manage-module-activation']);

    $this->actingAs($manager)
        ->withSession([ConsoleSelection::SESSION_BRAND => $this->brand->getKey(), ConsoleSelection::SESSION_EVENT => null])
        ->get("{$this->admin}/galleries")
        ->assertNotFound()
        ->assertInertia(fn ($page) => $page
            ->component('admin/ModuleInactive')
            ->where('settingsUrl', "/admin/brands/{$this->brand->getKey()}/edit#modules"));
});

it('treats an image of another gallery as unknown on update, remove and reorder', function (): void {
    $gallery = Gallery::factory()->create();
    $other = Gallery::factory()->create();
    $own = galleryReadyImage($gallery);
    $foreign = galleryReadyImage($other);

    $this->actingAs($this->editor)->patch("{$this->admin}/galleries/{$gallery->id}/images/{$foreign->id}", ['caption' => 'Hijacked'])->assertNotFound();
    $this->actingAs($this->editor)->post("{$this->admin}/galleries/{$gallery->id}/images/remove", ['ids' => [$foreign->id]])->assertRedirect();
    $this->actingAs($this->editor)->put("{$this->admin}/galleries/{$gallery->id}/images/order", ['ids' => [$foreign->id, $own->id]])->assertSessionHasErrors('ids');

    expect($foreign->refresh()->caption)->toBeNull()
        ->and(GalleryImage::withoutBrandScope()->whereKey($foreign->id)->exists())->toBeTrue();
});

it('refuses to move images into a gallery of another brand', function (): void {
    $from = Gallery::factory()->create();
    $image = galleryReadyImage($from);

    $otherBrand = Brand::factory()->create(['operator_id' => $this->operator->getKey()]);
    $this->activateModule('gallery', $otherBrand);
    $this->withBrand($otherBrand);
    $to = Gallery::factory()->create();
    $this->withBrand($this->brand);

    $this->actingAs($this->editor)->post("{$this->admin}/galleries/{$from->id}/images/move", ['ids' => [$image->id], 'target' => $to->id])
        ->assertSessionHasErrors('target');

    expect($image->refresh()->gallery_id)->toBe($from->id);
});
