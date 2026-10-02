<?php

declare(strict_types=1);

namespace Konventix\Gallery\Access;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Konventix\Gallery\Data\ExpandedImageData;
use Konventix\Gallery\Data\GalleryImageData;
use Konventix\Gallery\Data\GalleryImagePageData;
use Konventix\Gallery\Data\GalleryTileData;
use Konventix\Gallery\Data\OpenGraphData;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Media\GalleryImageUrls;
use Konventix\Gallery\Models\EventSummary;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Interactions\InteractionsReader;
use Konventix\Platform\Interactions\Subjects;
use UnexpectedValueException;

/**
 * Turns a visible gallery into page data (spec §6). The grid is ordered by
 * `(sort_key, id)` and cursor-paginated on the same pair; a deep link to
 * image 66 grows the first page to the page that holds it (up to 600
 * images) so the server-rendered grid has a row to open the panel under.
 * Alt text: the image's own, else its caption, else "Image n of m"
 * (ADR-0055).
 */
final class GalleryPresenter
{
    public const int PAGE = 60;

    public const int MAX_FIRST_PAGE = 600;

    public function __construct(private readonly InteractionsReader $reader) {}

    /**
     * @param  Collection<int, Gallery>  $galleries
     * @return list<GalleryTileData>
     */
    public function tiles(Collection $galleries): array
    {
        $ids = $galleries->pluck('id')->all();
        $events = EventSummary::query()->whereIn('event_id', $galleries->pluck('event_id')->filter()->all())->get()->keyBy('event_id');
        $covers = GalleryImage::query()
            ->whereIn('id', $galleries->pluck('cover_image_id')->filter()->all())
            ->whereIn('gallery_id', $ids)
            ->where('processing_state', ImageProcessingState::Ready)
            ->get()
            ->keyBy('gallery_id');
        $firsts = GalleryImage::query()
            ->whereIn('gallery_id', array_values(array_diff($ids, $covers->keys()->all())))
            ->where('processing_state', ImageProcessingState::Ready)
            ->orderBy('gallery_id')->orderBy('sort_key')->orderBy('id')
            ->selectRaw('distinct on (gallery_id) *')
            ->get()
            ->keyBy('gallery_id');

        $coverOf = fn (Gallery $gallery): ?GalleryImage => $covers->get($gallery->id) ?? $firsts->get($gallery->id);
        $pairs = [];

        foreach ($galleries as $gallery) {
            if (($cover = $coverOf($gallery)) !== null) {
                $pairs[] = [$gallery, $cover];
            }
        }

        $thumbs = GalleryImageUrls::forPairs($pairs, 'thumb');

        return array_values($galleries->values()->map(function (Gallery $gallery) use ($events, $coverOf, $thumbs): GalleryTileData {
            $cover = $coverOf($gallery);

            return new GalleryTileData(
                slug: $gallery->slug,
                name: $gallery->name,
                eventName: $gallery->event_id === null ? null : $events->get($gallery->event_id)?->name,
                imageCount: (int) $gallery->getAttribute('ready_count'),
                coverUrl: $cover === null ? null : $thumbs[$cover->id],
                coverAlt: $cover === null ? $gallery->name : ($cover->alt_text ?? $cover->caption ?? $gallery->name),
            );
        })->all());
    }

    public function page(Gallery $gallery, ?string $cursor, int $size = self::PAGE): GalleryImagePageData
    {
        $decoded = $this->validCursor($cursor);
        $query = $gallery->readyImages();

        if ($decoded !== null) {
            $query->whereRaw('(sort_key, id) > (?, ?)', [$decoded['sort_key'], $decoded['id']]);
        }

        $images = $query->limit($size + 1)->get();
        $more = $images->count() > $size;
        $images = $images->take($size)->values();
        $offset = $images->isEmpty() ? 0 : $this->position($images->first()) - 1;

        return new GalleryImagePageData(
            images: $this->present($gallery, $images, $offset),
            nextCursor: $more ? (new Cursor(['sort_key' => $images->last()->sort_key, 'id' => $images->last()->id]))->encode() : null,
        );
    }

    /**
     * @return array{sort_key: string, id: string}|null null for anything a
     *                                                  cursor of ours could not have been
     */
    private function validCursor(?string $cursor): ?array
    {
        $decoded = $cursor === null ? null : Cursor::fromEncoded($cursor);

        if ($decoded === null) {
            return null;
        }

        try {
            $sortKey = $decoded->parameter('sort_key');
            $id = $decoded->parameter('id');
        } catch (UnexpectedValueException) {
            return null;
        }

        if (! is_string($sortKey) || ! is_string($id) || strlen($sortKey) > 48 || str_contains($sortKey, "\0") || ! Str::isUlid($id)) {
            return null;
        }

        return ['sort_key' => $sortKey, 'id' => $id];
    }

    public function firstPageIncluding(Gallery $gallery, ?GalleryImage $image): GalleryImagePageData
    {
        $size = self::PAGE;

        if ($image !== null) {
            $size = (int) min(self::MAX_FIRST_PAGE, max(self::PAGE, (int) ceil($this->position($image) / self::PAGE) * self::PAGE));
        }

        return $this->page($gallery, null, $size);
    }

    public function position(GalleryImage $image): int
    {
        return GalleryImage::query()
            ->where('gallery_id', $image->gallery_id)
            ->where('processing_state', ImageProcessingState::Ready)
            ->whereRaw('(sort_key, id) < (?, ?)', [$image->sort_key, $image->id])
            ->count() + 1;
    }

    public function expanded(Gallery $gallery, GalleryImage $image, ?Authenticatable $viewer): ExpandedImageData
    {
        $position = $this->position($image);
        $total = $gallery->readyImages()->count();
        $neighbour = fn (bool $after): ?string => $gallery->readyImages()
            ->reorder()
            ->whereRaw($after ? '(sort_key, id) > (?, ?)' : '(sort_key, id) < (?, ?)', [$image->sort_key, $image->id])
            ->orderBy('sort_key', $after ? 'asc' : 'desc')
            ->orderBy('id', $after ? 'asc' : 'desc')
            ->value('id');

        return new ExpandedImageData(
            image: $this->present($gallery, collect([$image]), $position - 1)[0],
            total: $total,
            previousId: $neighbour(false),
            nextId: $neighbour(true),
            interactions: $this->reader->summary(app(Subjects::class)->resolve('gallery', 'image', $image->id, $viewer), $viewer),
        );
    }

    public function openGraph(Gallery $gallery, ?GalleryImage $image): ?OpenGraphData
    {
        if (! $gallery->isServedPublicly()) {
            return null;
        }

        $cover = $image ?? $gallery->readyImages()->whereKey($gallery->cover_image_id)->first() ?? $gallery->readyImages()->first();

        return new OpenGraphData(
            title: $image?->caption !== null ? "{$gallery->name}: {$image->caption}" : $gallery->name,
            description: $gallery->description,
            image: $cover === null ? null : GalleryImageUrls::for($gallery, $cover, 'large'),
            url: url($image === null ? "/gallery/{$gallery->slug}" : "/gallery/{$gallery->slug}/{$image->id}"),
        );
    }

    /**
     * @param  Collection<int, GalleryImage>  $images
     * @return list<GalleryImageData>
     */
    private function present(Gallery $gallery, Collection $images, int $offset): array
    {
        $counts = $this->reader->counts('gallery', 'image', array_values(array_map(static fn (GalleryImage $image): string => $image->id, $images->all())));
        $total = $gallery->readyImages()->count();
        $thumbs = GalleryImageUrls::forMany($gallery, $images, 'thumb');
        $larges = GalleryImageUrls::forMany($gallery, $images, 'large');

        return array_values($images->values()->map(fn (GalleryImage $image, int $index): GalleryImageData => new GalleryImageData(
            id: $image->id,
            thumbUrl: $thumbs[$image->id],
            largeUrl: $larges[$image->id],
            alt: $image->alt_text ?? $image->caption ?? __('Image :n of :total', ['n' => $offset + $index + 1, 'total' => $total]),
            caption: $image->caption,
            likeCount: $counts[$image->id]['reactions'] ?? 0,
            position: $offset + $index + 1,
        ))->all());
    }
}
