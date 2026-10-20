<?php

declare(strict_types=1);

namespace Konventix\Platform\Brands;

use Konventix\Platform\Data\MediaItemData;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Models\StaticPage;

/**
 * Side reads of the brand editor and the page editor behind a proven brand
 * (step-5 R12): the images their asset pickers offer.
 */
final class BrandConsoleReader
{
    /**
     * How many images a picker offers. A cap rather than pagination: the
     * picker is a shortcut for a brand's handful of marks, and the media
     * library page is where a large collection is actually browsed.
     */
    public const int PICKABLE_MEDIA = 200;

    /**
     * Brand-owned library images only — a brand may not wear another brand's
     * file. The usage count is loaded here (MediaItemData would query per row
     * otherwise), escaping BrandScope inside the subquery: the admin host
     * hardens it to zero.
     *
     * @return list<MediaItemData>
     */
    public function pickableMedia(Brand $brand, MediaLibrary $library, bool $libraryOnly = true): array
    {
        return array_values(MediaItem::withoutBrandScope()
            ->withCount(['usages' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->where('brand_id', $brand->getKey())
            ->when($libraryOnly, fn ($query) => $query->where('access', MediaAccess::Library->value))
            ->where('mime_type', 'like', 'image/%')
            ->latest()
            ->limit(self::PICKABLE_MEDIA)
            ->get()
            ->map(fn (MediaItem $item): MediaItemData => MediaItemData::fromModel($item, $library))
            ->all());
    }

    /**
     * The dashboard's static page tile (operator users): pages across the
     * console scope's brands. Removed with the tile in 5b.
     *
     * @param  list<string>  $brandIds
     */
    public function pageCount(array $brandIds): int
    {
        return StaticPage::withoutBrandScope()->whereIn('brand_id', $brandIds)->count();
    }
}
