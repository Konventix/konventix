<?php

declare(strict_types=1);

namespace Konventix\Gallery\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Gallery\Access\GalleryAccess;
use Konventix\Gallery\Actions\RemoveGalleryImages;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Media\GalleryImageUrls;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Interactions\SubjectDescription;
use Konventix\Platform\Interactions\SubjectType;

/**
 * A gallery image as an interactions subject (ADR-0076/0077): the gallery's
 * visibility decides who reads and writes (D-GAL-02), its comment mode
 * applies (D-INT-05), and "remove subject" deletes the image with its
 * files. `describe()` runs on the operator host: no ambient brand there.
 */
final class GalleryImageSubjectType implements SubjectType
{
    public function module(): string
    {
        return 'gallery';
    }

    public function type(): string
    {
        return 'image';
    }

    public function exists(string $id): bool
    {
        return GalleryImage::query()->whereKey($id)->where('processing_state', ImageProcessingState::Ready)->exists();
    }

    public function canView(?Authenticatable $user, string $id): bool
    {
        $gallery = $this->gallery($id);

        return $gallery !== null && app(GalleryAccess::class)->canView($gallery, $user === null ? null : (string) $user->getAuthIdentifier());
    }

    public function canInteract(Authenticatable $user, string $id): bool
    {
        return $this->canView($user, $id);
    }

    public function commentMode(string $id): CommentMode
    {
        $gallery = $this->gallery($id);

        return $gallery === null ? CommentMode::Off : $gallery->comment_mode;
    }

    public function describe(string $id): SubjectDescription
    {
        $image = GalleryImage::withoutBrandScope()->find($id);
        $gallery = $image === null ? null : Gallery::withoutBrandScope()->find($image->gallery_id);

        if ($image === null || $gallery === null) {
            return new SubjectDescription(__('Removed image'), null);
        }

        return new SubjectDescription(
            label: $image->caption ?? __('Image in :gallery', ['gallery' => $gallery->name]),
            url: "/gallery/{$gallery->slug}/{$image->id}",
            thumbnailUrl: GalleryImageUrls::preview($image, 'thumb'),
            eventId: $gallery->event_id,
            removable: true,
        );
    }

    public function removeSubject(string $id, string $reason, ?string $moderatorUserId): void
    {
        $image = GalleryImage::withoutBrandScope()->find($id);

        if ($image !== null) {
            // Platform's report resolution has already checked the moderator's
            // own capability (`platform.moderate-interactions`) and hands the
            // moderator over only for this module's audit trail, so the
            // removal runs as the named moderation actor: a moderator need not
            // also hold `gallery.manage-galleries` (ADR-0015).
            app(ActionDispatcher::class)->as(Actor::system('gallery:moderation'))->dispatch(
                RemoveGalleryImages::class,
                Gallery::withoutBrandScope()->findOrFail($image->gallery_id),
                [$id],
            );
        }
    }

    private function gallery(string $imageId): ?Gallery
    {
        $galleryId = GalleryImage::query()->whereKey($imageId)->where('processing_state', ImageProcessingState::Ready)->value('gallery_id');

        return $galleryId === null ? null : Gallery::query()->whereKey($galleryId)->first();
    }
}
