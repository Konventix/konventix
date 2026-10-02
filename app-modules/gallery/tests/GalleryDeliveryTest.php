<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Media\GalleryImageUrls;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Registration\Models\Registration;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;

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

/**
 * @return array{0: User, 1: Brand, 2: GalleryImage}
 */
function galleryPreviewConsole(array $permissions, ?string $originalName = 'holiday.jpg'): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.gallery-preview.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Preview Role', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);
    $user = User::factory()->create();
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    $brand = test()->withBrand(Brand::factory()->for($operator)->create());
    test()->activateModule('gallery', $brand);
    $image = galleryReadyImage(Gallery::factory()->create(), ['original_filename' => $originalName]);

    return [$user, $brand, $image];
}

it('403s a console user with neither gallery nor moderation capability', function (): void {
    [$user, , $image] = galleryPreviewConsole(['platform.access-admin']);

    $this->actingAs($user)->get("http://admin.gallery-preview.test/admin/galleries/images/{$image->id}/thumb")->assertForbidden();
});

it('lets a moderator-only user see a draft image', function (): void {
    [$user, , $image] = galleryPreviewConsole(['platform.access-admin', 'platform.moderate-interactions']);

    $this->actingAs($user)->get("http://admin.gallery-preview.test/admin/galleries/images/{$image->id}/large")->assertOk();
});

it('keeps the original, with its camera data, from a moderator-only user', function (): void {
    [$user, , $image] = galleryPreviewConsole(['platform.access-admin', 'platform.moderate-interactions']);

    $this->actingAs($user)->get("http://admin.gallery-preview.test/admin/galleries/images/{$image->id}/original")->assertForbidden();
});

it('404s the console preview for another operator\'s brand image and for a brand with Gallery off', function (): void {
    [$user, $brand, $image] = galleryPreviewConsole(['platform.access-admin', 'gallery.manage-galleries']);
    $url = "http://admin.gallery-preview.test/admin/galleries/images/{$image->id}/thumb";

    $this->actingAs($user)->get($url)->assertOk();

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('gallery'));
    $this->get($url)->assertNotFound();

    $this->activateModule('gallery', $brand);
    $other = $this->withBrand(Brand::factory()->create());
    $this->activateModule('gallery', $other);
    $foreign = galleryReadyImage(Gallery::factory()->create());

    $this->get("http://admin.gallery-preview.test/admin/galleries/images/{$foreign->id}/thumb")->assertNotFound();
});

it('serves the original as an uncached attachment, named even without an original file name', function (): void {
    [$user, , $image] = galleryPreviewConsole(['platform.access-admin', 'gallery.manage-galleries']);

    $response = $this->actingAs($user)->get("http://admin.gallery-preview.test/admin/galleries/images/{$image->id}/original")->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('holiday.jpg');

    $image->forceFill(['original_filename' => null])->save();
    $unnamed = $this->get("http://admin.gallery-preview.test/admin/galleries/images/{$image->id}/original")->assertOk();
    expect($unnamed->headers->get('Content-Disposition'))->toContain('attachment')->toContain("image-{$image->id}.jpg");
});

it('404s the console preview of a sibling brand\'s image for a user whose role is bound to one brand', function (): void {
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.gallery-sibling.test'])->save();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'gal-sib-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'gal-sib-b']);

    $images = [];

    foreach ([$a, $b] as $brand) {
        $this->withBrand($brand);
        $this->activateModule('gallery', $brand);
        $images[$brand->slug] = galleryReadyImage(Gallery::factory()->create());
    }

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($a->getKey());
    $capabilities = ['platform.access-admin', 'gallery.manage-galleries'];

    foreach ($capabilities as $name) {
        Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Brand A editor', 'guard_name' => 'web', 'brand_id' => $a->getKey()]);
    $role->givePermissionTo($capabilities);
    $user = User::factory()->create();
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();

    $this->actingAs($user)->withSession([ConsoleSelection::SESSION_BRAND => $a->getKey(), ConsoleSelection::SESSION_EVENT => null]);

    $this->get("http://admin.gallery-sibling.test/admin/galleries/images/{$images['gal-sib-a']->id}/thumb")->assertOk();
    $this->get("http://admin.gallery-sibling.test/admin/galleries/images/{$images['gal-sib-b']->id}/thumb")->assertNotFound();
});
