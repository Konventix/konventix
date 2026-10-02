<?php

declare(strict_types=1);

namespace Konventix\Gallery\Blocks;

use Konventix\Gallery\Access\GalleryPresenter;
use Konventix\Gallery\Access\VisibleGalleries;
use Konventix\Gallery\Data\Blocks\GalleriesBlockData;
use Konventix\Gallery\Data\Blocks\GalleriesBlockResolvedData;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ResolvesBlockProps;

/**
 * The "Galleries" page block (#412): picked or latest galleries as preview
 * cards. The stored payload holds ULIDs and a mode only; `resolve()` applies
 * the viewer's visibility, so a gallery they may not see drops out silently
 * and nothing visible renders nothing (D-GAL-08).
 */
final class GalleriesBlock implements BlockType, HasBlockEditor, ResolvesBlockProps
{
    public const string KEY = 'galleries';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'gallery';
    }

    public function component(): string
    {
        return 'gallery/blocks/GalleriesBlock';
    }

    public function dataClass(): string
    {
        return GalleriesBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        // Stored JSON is validated on save, but a hand-edited row must never
        // take the page down (SponsorsBlock precedent): an unknown mode
        // shows nothing.
        $mode = $data['mode'] ?? 'latest';

        if (! in_array($mode, ['pick', 'latest'], true)) {
            return (new GalleriesBlockResolvedData(galleries: []))->toArray();
        }

        $ids = is_array($data['galleryIds'] ?? null) ? array_values(array_filter($data['galleryIds'], is_string(...))) : [];
        $latest = is_int($data['latest'] ?? null) ? max(1, min(12, $data['latest'])) : 3;
        $eventId = is_string($data['eventId'] ?? null) ? $data['eventId'] : null;
        $viewerId = auth()->id() === null ? null : (string) auth()->id();
        $visible = app(VisibleGalleries::class)->query($viewerId);

        $galleries = $mode === 'pick'
            ? $visible->whereKey($ids)->get()->sortBy(fn (Gallery $gallery): int => (int) array_search($gallery->id, $ids, true))->values()
            : $visible->when($eventId !== null, fn ($query) => $query->where('event_id', $eventId))->orderByDesc('published_at')->orderByDesc('id')->limit($latest)->get();

        return (new GalleriesBlockResolvedData(galleries: app(GalleryPresenter::class)->previews($galleries, 5)))->toArray();
    }

    public function label(): string
    {
        return __('Galleries');
    }

    public function editorComponent(): string
    {
        return 'gallery/blocks/editors/GalleriesEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['mode' => 'latest', 'galleryIds' => [], 'latest' => 3, 'eventId' => null];
    }
}
