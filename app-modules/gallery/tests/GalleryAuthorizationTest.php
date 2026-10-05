<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Konventix\Gallery\Actions\CreateGallery;
use Konventix\Gallery\Actions\DeleteGallery;
use Konventix\Gallery\Actions\MoveGalleryImages;
use Konventix\Gallery\Actions\PublishGallery;
use Konventix\Gallery\Actions\RemoveGalleryImages;
use Konventix\Gallery\Actions\ReorderGalleryImages;
use Konventix\Gallery\Actions\SyncGalleryMediaAccess;
use Konventix\Gallery\Actions\UnpublishGallery;
use Konventix\Gallery\Actions\UpdateGallery;
use Konventix\Gallery\Actions\UpdateGalleryImage;
use Konventix\Gallery\Actions\UploadGalleryImage;
use Konventix\Gallery\Data\GalleryInput;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Gallery\Queries\EventSummariesQuery;
use Konventix\Gallery\Queries\GalleriesQuery;
use Konventix\Gallery\Queries\GalleryImagesQuery;
use Konventix\Gallery\Queries\ModeratedGalleryImagesQuery;
use Konventix\Gallery\Queries\PageEditorGalleriesQuery;
use Konventix\Gallery\Queries\ViewableGalleriesQuery;
use Konventix\Gallery\Queries\ViewableImagesQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for Gallery (spec Part D): one denial test per Action — refused
 * without the capability, audited, nothing changed — then the row half and the
 * Queries, the participant ones included. The console behaviour itself stays
 * pinned by GalleryConsoleTest, GalleryDeliveryTest and GalleryLifecycleTest,
 * the visitor's and member's by GalleryPagesTest and GalleryVisibilityMatrixTest.
 */
beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('gallery', $this->brand);
});

function galleryDeniedInput(string $slug = 'denied'): GalleryInput
{
    return GalleryInput::from([
        'name' => 'Denied',
        'slug' => $slug,
        'description' => null,
        'eventId' => null,
        'visibility' => 'public',
        'commentMode' => 'open',
        'coverImageId' => null,
    ]);
}

it('refuses CreateGallery without ManageGalleries, audited', function (): void {
    galleryAssertDenied(CreateGallery::class, (string) $this->brand->getKey(), galleryDeniedInput());

    expect(Gallery::withoutBrandScope()->count())->toBe(0);
});

it('refuses UpdateGallery without ManageGalleries, audited', function (): void {
    $gallery = Gallery::factory()->create(['name' => 'Before', 'slug' => 'before']);

    galleryAssertDenied(UpdateGallery::class, $gallery, galleryDeniedInput('after'));

    expect($gallery->fresh()->name)->toBe('Before');
});

it('refuses DeleteGallery without ManageGalleries, audited', function (): void {
    $gallery = Gallery::factory()->create();

    galleryAssertDenied(DeleteGallery::class, $gallery);

    expect(Gallery::withoutBrandScope()->whereKey($gallery->id)->exists())->toBeTrue();
});

it('refuses PublishGallery without ManageGalleries, audited', function (): void {
    $gallery = Gallery::factory()->create();
    GalleryImage::factory()->ready()->create(['gallery_id' => $gallery->id]);

    galleryAssertDenied(PublishGallery::class, $gallery);

    expect($gallery->fresh()->state)->toBe(GalleryState::Draft);
});

it('refuses UnpublishGallery without ManageGalleries, audited', function (): void {
    $gallery = Gallery::factory()->published()->create();

    galleryAssertDenied(UnpublishGallery::class, $gallery);

    expect($gallery->fresh()->state)->toBe(GalleryState::Published);
});

it('refuses SyncGalleryMediaAccess without ManageGalleries, audited', function (): void {
    $gallery = Gallery::factory()->published()->create();

    galleryAssertDenied(SyncGalleryMediaAccess::class, $gallery, false);

    expect($gallery->fresh()->storage_epoch)->toBe($gallery->storage_epoch);
});

it('refuses UploadGalleryImage without ManageGalleries, audited', function (): void {
    $gallery = Gallery::factory()->create();

    galleryAssertDenied(UploadGalleryImage::class, $gallery, UploadedFile::fake()->image('photo.jpg'), null);

    expect(GalleryImage::withoutBrandScope()->count())->toBe(0);
});

it('refuses UpdateGalleryImage without ManageGalleries, audited', function (): void {
    $gallery = Gallery::factory()->create();
    $image = GalleryImage::factory()->ready()->create(['gallery_id' => $gallery->id, 'caption' => 'Before']);

    galleryAssertDenied(UpdateGalleryImage::class, $image, 'After', null);

    expect($image->fresh()->caption)->toBe('Before');
});

it('refuses ReorderGalleryImages without ManageGalleries, audited', function (): void {
    $gallery = Gallery::factory()->create();
    $image = GalleryImage::factory()->ready()->create(['gallery_id' => $gallery->id]);

    galleryAssertDenied(ReorderGalleryImages::class, $gallery, [$image->id]);

    expect($image->fresh()->sort_key)->toBe($image->sort_key);
});

it('refuses RemoveGalleryImages without ManageGalleries, audited', function (): void {
    $gallery = Gallery::factory()->create();
    $image = GalleryImage::factory()->ready()->create(['gallery_id' => $gallery->id]);

    galleryAssertDenied(RemoveGalleryImages::class, $gallery, [$image->id]);

    expect(GalleryImage::withoutBrandScope()->whereKey($image->id)->exists())->toBeTrue();
});

it('refuses MoveGalleryImages without ManageGalleries, audited', function (): void {
    $from = Gallery::factory()->create(['slug' => 'from']);
    $to = Gallery::factory()->create(['slug' => 'to']);
    $image = GalleryImage::factory()->ready()->create(['gallery_id' => $from->id]);

    galleryAssertDenied(MoveGalleryImages::class, $from, $to, [$image->id]);

    expect($image->fresh()->gallery_id)->toBe($from->id);
});

it('lets a person with the capability act only inside a resolved console scope of a brand that runs Gallery', function (): void {
    [$operator, $editor] = galleryConsole($this->brand);
    $image = GalleryImage::factory()->ready()->create(['gallery_id' => Gallery::factory()->create()->id, 'caption' => 'Before']);

    // The operator's team is the one the console middleware would set.
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($editor->fresh());

    // The capability is held, but no console request resolved a scope: refused.
    expect(fn () => app(ActionDispatcher::class)->dispatch(UpdateGalleryImage::class, $image, 'After', null))
        ->toThrow(AuthorizationDenied::class);
    expect($image->fresh()->caption)->toBe('Before');

    app(ConsoleScope::class)->resolve($operator, $editor);

    app(ActionDispatcher::class)->dispatch(UpdateGalleryImage::class, $image, 'After', null);

    expect($image->fresh()->caption)->toBe('After');
});

it('refuses MoveGalleryImages into a gallery of a brand that does not run Gallery, both galleries being asked', function (): void {
    [$operator, $editor] = galleryConsole($this->brand);
    $from = Gallery::factory()->create(['slug' => 'from']);
    $image = GalleryImage::factory()->ready()->create(['gallery_id' => $from->id]);

    // A sibling brand of the same operator that does not run Gallery: the
    // dispatcher's console-scope guard lets it through, so the row rule is
    // what refuses it (a brand of another operator never gets that far: the
    // dispatcher answers it with a 404 first).
    $this->withBrand(Brand::factory()->create());
    $foreign = Gallery::factory()->create(['slug' => 'foreign']);
    $this->withBrand($this->brand);

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($editor->fresh());
    app(ConsoleScope::class)->resolve($operator, $editor);

    // `$from` is the person's own, `$to` is not: the row rule asks both.
    expect(fn () => app(ActionDispatcher::class)->dispatch(MoveGalleryImages::class, $from, $foreign, [$image->id]))
        ->toThrow(AuthorizationDenied::class);

    expect($image->fresh()->gallery_id)->toBe($from->id);
});

it('lets a system actor through the row rule', function (): void {
    $image = GalleryImage::factory()->ready()->create(['gallery_id' => Gallery::factory()->create()->id]);

    app(ActionDispatcher::class)->as(Actor::system('gallery:test'))->dispatch(UpdateGalleryImage::class, $image, 'Named', null);

    expect($image->fresh()->caption)->toBe('Named');
});

it('asks every console Query for its own capability', function (): void {
    $this->actingAs(User::factory()->create());
    $dispatcher = app(ActionDispatcher::class);

    foreach ([GalleriesQuery::class, PageEditorGalleriesQuery::class, GalleryImagesQuery::class, ModeratedGalleryImagesQuery::class, EventSummariesQuery::class] as $query) {
        expect(fn () => $dispatcher->query($query, [$this->brand->getKey()]))->toThrow(AuthorizationDenied::class);
    }
});

it('reads galleries as a visitor under the named public actor and as a signed-in person', function (): void {
    Gallery::factory()->published()->create(['slug' => 'open']);
    Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['slug' => 'members']);
    Gallery::factory()->create(['slug' => 'draft']);

    $visitor = app(ActionDispatcher::class)->as(Actor::system('gallery:public'));

    expect($visitor->query(ViewableGalleriesQuery::class)->orderBy('slug')->pluck('slug')->all())->toBe(['open']);

    $this->actingAs(User::factory()->create());

    expect(app(ActionDispatcher::class)->query(ViewableGalleriesQuery::class)->orderBy('slug')->pluck('slug')->all())->toBe(['members', 'open']);
});

it('reads only the ready images of galleries the viewer may see', function (): void {
    $open = Gallery::factory()->published()->create(['slug' => 'open']);
    $members = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['slug' => 'members']);
    $visible = GalleryImage::factory()->ready()->create(['gallery_id' => $open->id]);
    $hidden = GalleryImage::factory()->ready()->create(['gallery_id' => $members->id]);
    $pending = GalleryImage::factory()->create(['gallery_id' => $open->id]);

    $visitor = app(ActionDispatcher::class)->as(Actor::system('gallery:public'));

    expect($visitor->query(ViewableImagesQuery::class)->pluck('id')->all())->toBe([$visible->id])
        ->and($visitor->query(ViewableImagesQuery::class)->find($hidden->id))->toBeNull()
        ->and($visitor->query(ViewableImagesQuery::class)->find($pending->id))->toBeNull();

    $this->actingAs(User::factory()->create());

    expect(app(ActionDispatcher::class)->query(ViewableImagesQuery::class)->find($hidden->id))->not->toBeNull();
});
