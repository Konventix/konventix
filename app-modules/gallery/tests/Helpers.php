<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Models\Event;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Media\VariantFit;
use Konventix\Platform\Media\VariantSpec;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/*
 * Gallery's shared test helpers. Here rather than in a *Test.php because
 * Pest loads every module's `tests/Helpers.php` (tests/Pest.php).
 */

/**
 * Projects `$event` into Gallery's event read model the way Event's contract
 * event does in production (a factory-made event announces nothing).
 */
function galleryProjectEvent(Brand $brand, Event $event): void
{
    event(new EventCreated(
        eventId: (string) $event->getKey(),
        brandId: (string) $brand->getKey(),
        slug: $event->slug,
        name: $event->name,
        startsAt: $event->starts_at->utc()->format('Y-m-d H:i:s'),
        endsAt: $event->ends_at->utc()->format('Y-m-d H:i:s'),
        timezone: $event->timezone,
        predecessorEventId: null,
    ));
}

/**
 * A ready image of `$gallery`: a real JPEG stored through `ProtectedMedia`
 * (public while the gallery is served publicly, protected otherwise), its
 * thumb and large variants rendered inline. The caller fakes the media disk
 * first (`Storage::fake('media')`).
 *
 * @param  array<string, mixed>  $attributes
 */
function galleryReadyImage(Gallery $gallery, array $attributes = []): GalleryImage
{
    $path = tempnam(sys_get_temp_dir(), 'gal').'.jpg';
    file_put_contents($path, platformJpegWithExif(800, 600));

    $media = app(ProtectedMedia::class);
    $mediaId = $media->store(
        $gallery->brand_id,
        new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true),
        $gallery->isServedPublicly() ? MediaAccess::Public : MediaAccess::Protected,
        null,
    );
    $media->renderVariants($mediaId, [new VariantSpec('thumb', VariantFit::Square, 360), new VariantSpec('large', VariantFit::LongEdge, 2048)]);

    return GalleryImage::factory()->ready()->create(['gallery_id' => $gallery->id, 'media_item_id' => $mediaId, 'storage_epoch' => $gallery->storage_epoch, ...$attributes]);
}

/**
 * A console operator and an editor of `$brand` with Gallery's capability.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function galleryConsole(Brand $brand, ?array $permissions = null, string $host = 'admin.gallery.test'): array
{
    return interactionsConsole($brand, $permissions ?? ['platform.access-admin', 'gallery.manage-galleries'], $host);
}

/**
 * Dispatches `$action` as a signed-in person who holds no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, and
 * an audited `authorization.denied` carrying the Action's class and
 * capability with the person as actor.
 */
function galleryAssertDenied(string $action, mixed ...$arguments): void
{
    $user = User::factory()->create();
    test()->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments))->toThrow(AuthorizationDenied::class);

    $audit = DB::table('audit_log_entries')
        ->where('action', 'authorization.denied')
        ->where('actor_id', (string) $user->getKey())
        ->get()
        ->first(fn (object $row): bool => (json_decode((string) $row->context, true)['action'] ?? null) === $action);

    expect($audit)->not->toBeNull()
        ->and($audit->actor_type)->toBe('user')
        ->and(json_decode((string) $audit->context, true)['capability'])->toBe($action::capability()->value);
}
