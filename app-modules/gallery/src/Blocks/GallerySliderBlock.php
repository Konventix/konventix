<?php

declare(strict_types=1);

namespace Konventix\Gallery\Blocks;

use Konventix\Gallery\Access\VisibleGalleries;
use Konventix\Gallery\Data\Blocks\GallerySliderBlockData;
use Konventix\Gallery\Data\Blocks\GallerySliderResolvedData;
use Konventix\Gallery\Data\Blocks\SlideData;
use Konventix\Gallery\Media\GalleryImageUrls;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ResolvesBlockProps;

/**
 * The "Gallery slider" page block (#412): one gallery as a large image with a
 * ten-dot window. The stored payload holds a ULID and options only;
 * `resolve()` applies the viewer's visibility and shows nothing for a gallery
 * they may not see (D-GAL-08).
 */
final class GallerySliderBlock implements BlockType, HasBlockEditor, ResolvesBlockProps
{
    public const string KEY = 'gallery-slider';

    public const int MAX_SLIDES = 60;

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
        return 'gallery/blocks/GallerySliderBlock';
    }

    public function dataClass(): string
    {
        return GallerySliderBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        $galleryId = is_string($data['galleryId'] ?? null) ? $data['galleryId'] : '';
        $autoplay = ($data['autoplay'] ?? false) === true;
        $interval = is_int($data['intervalSeconds'] ?? null) ? max(3, min(20, $data['intervalSeconds'])) : 6;
        $captions = ($data['showCaptions'] ?? true) !== false;
        $link = ($data['showGalleryLink'] ?? true) !== false;
        $viewerId = auth()->id() === null ? null : (string) auth()->id();
        $gallery = $galleryId === '' ? null : app(VisibleGalleries::class)->query($viewerId)->whereKey($galleryId)->first();

        if ($gallery === null) {
            return GallerySliderResolvedData::hidden()->toArray();
        }

        $images = $gallery->readyImages()->limit(self::MAX_SLIDES)->get();
        $total = $images->count();
        $urls = GalleryImageUrls::forMany($gallery, $images, 'large');
        $slides = array_values($images->values()
            ->filter(fn (GalleryImage $image): bool => isset($urls[$image->id]))
            ->map(fn (GalleryImage $image, int $index): SlideData => new SlideData(
                id: $image->id,
                url: $urls[$image->id],
                alt: $image->alt_text ?? $image->caption ?? __('Image :n of :total', ['n' => $index + 1, 'total' => $total]),
                caption: $image->caption,
            ))->all());

        return (new GallerySliderResolvedData(
            found: $slides !== [],
            galleryName: $gallery->name,
            galleryUrl: route('gallery.show', ['slug' => $gallery->slug]),
            slides: $slides,
            autoplay: $autoplay,
            intervalSeconds: $interval,
            showCaptions: $captions,
            showGalleryLink: $link,
        ))->toArray();
    }

    public function label(): string
    {
        return __('Gallery slider');
    }

    public function editorComponent(): string
    {
        return 'gallery/blocks/editors/GallerySliderEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['galleryId' => '', 'autoplay' => false, 'intervalSeconds' => 6, 'showCaptions' => true, 'showGalleryLink' => true];
    }
}
