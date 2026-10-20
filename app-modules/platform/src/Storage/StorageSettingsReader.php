<?php

declare(strict_types=1);

namespace Konventix\Platform\Storage;

use Illuminate\Support\Collection;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Models\MediaItem;

/**
 * The storage pages' side reads behind proven brands (step-5 R12).
 */
final class StorageSettingsReader
{
    /** @return Collection<string, BrandStorageSetting> keyed by brand id */
    public function settingsByBrand(): Collection
    {
        return BrandStorageSetting::withoutBrandScope()->get()->keyBy('brand_id');
    }

    public function settingFor(string $brandId): ?BrandStorageSetting
    {
        return BrandStorageSetting::withoutBrandScope()->where('brand_id', $brandId)->first();
    }

    /** Items already stored in the brand's own bucket — what a disk switch would strand. */
    public function itemsOnOwnBucket(string $brandId): int
    {
        return MediaItem::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('disk', 'media:'.$brandId)
            ->count();
    }
}
