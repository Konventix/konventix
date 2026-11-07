<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Illuminate\Support\Collection;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Storage\DiskResolver;
use Konventix\Platform\Storage\StorageSettingsReader;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One brand's line on the storage settings list. `diskForNewUploads` is where
 * new files go; `itemsInOwnBucket` is what already sits on the brand's own
 * bucket. A migration in progress shows both.
 */
#[TypeScript]
final class StorageBrandRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $bucket,
        public readonly bool $publicDirect,
        public readonly string $diskForNewUploads,
        public readonly int $itemsInOwnBucket,
    ) {}

    /**
     * @param  iterable<Brand>  $brands
     * @param  Collection<string, BrandStorageSetting>  $settings  keyed by brand id
     * @return list<array<string, mixed>>
     */
    public static function ofBrands(iterable $brands, Collection $settings, DiskResolver $disks, StorageSettingsReader $reader): array
    {
        $rows = [];

        foreach ($brands as $brand) {
            $brandId = (string) $brand->getKey();
            $row = $settings->get($brandId);

            $rows[] = (new self(
                $brandId,
                $brand->name,
                $row?->bucket,
                (bool) $row?->public_direct,
                $disks->mediaDiskNameFor($brandId),
                $reader->itemsOnOwnBucket($brandId),
            ))->toArray();
        }

        return $rows;
    }
}
