<?php

declare(strict_types=1);

namespace Konventix\Gallery\Access;

use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Audience\EventAudience;

/**
 * D-GAL-02 in one place: the gallery page, image URLs, image files, blocks,
 * the event section and every interaction ask this, so none of them can
 * disagree. `members` is every signed-in person on the brand's host — the
 * `PageVisibility::Members` rule; signing in on a brand host is what makes
 * one its member (Identity's `RecordBrandMembership`). `event` asks
 * Platform's `EventAudience` (D-AUD-01). A draft is visible to nobody here;
 * the console has its own preview route. Scoped: memo per request.
 */
final class GalleryAccess
{
    /** @var array<string, bool> */
    private array $memo = [];

    public function canView(Gallery $gallery, ?string $viewerId): bool
    {
        return $this->memo[$gallery->id.':'.($viewerId ?? '-')] ??= $gallery->state === GalleryState::Published && match ($gallery->visibility) {
            GalleryVisibility::Public => true,
            GalleryVisibility::Members => $viewerId !== null,
            GalleryVisibility::Event => $viewerId !== null && $gallery->event_id !== null && app(EventAudience::class)->includes($viewerId, $gallery->event_id),
        };
    }
}
