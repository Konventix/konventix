<?php

declare(strict_types=1);

namespace Konventix\Gallery\Access;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Models\EventSummary;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Audience\EventAudience;
use Konventix\Platform\Brands\BrandContext;

/**
 * The list-shaped twin of `GalleryAccess` (D-GAL-02): the published
 * galleries of the ambient brand a viewer may see, as a query, so listings,
 * slugs and the event section filter in SQL by the same rule.
 */
final class VisibleGalleries
{
    /**
     * @return Builder<Gallery>
     */
    public function query(?string $viewerId): Builder
    {
        $query = Gallery::query()->where('state', GalleryState::Published);

        if ($viewerId === null) {
            return $query->where('visibility', GalleryVisibility::Public);
        }

        $eventIds = app(EventAudience::class)->eventIdsFor($viewerId, (string) app(BrandContext::class)->id());

        return $query->where(fn (Builder $visible) => $visible
            ->whereIn('visibility', [GalleryVisibility::Public, GalleryVisibility::Members])
            ->orWhere(fn (Builder $event) => $event->where('visibility', GalleryVisibility::Event)->whereIn('event_id', $eventIds)));
    }

    public function bySlug(string $slug, ?string $viewerId): ?Gallery
    {
        return $this->query($viewerId)->where('slug', $slug)->first();
    }

    /**
     * @return Collection<int, Gallery>
     */
    public function forEndedEvent(string $eventId, ?string $viewerId, CarbonInterface $now): Collection
    {
        $ended = EventSummary::query()->where('event_id', $eventId)->where('ends_at', '<', $now)->exists();

        return $ended ? $this->query($viewerId)->where('event_id', $eventId)
            ->withCount(['images as ready_count' => fn ($query) => $query->where('processing_state', ImageProcessingState::Ready)])
            ->orderByDesc('published_at')->orderByDesc('id')->get() : new Collection;
    }
}
