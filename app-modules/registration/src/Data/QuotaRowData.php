<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Models\Quota;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's quota list: the quota against its capacity, the
 * seating category it counts (when it has one) and the types drawing on it.
 */
#[TypeScript]
final class QuotaRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly ?string $resourceTypeId,
        public readonly ?string $categoryName,
        public readonly int $capacity,
        public readonly int $consumed,
        public readonly int $remaining,
        /** @var list<string> */
        public readonly array $typeNames,
    ) {}

    /**
     * @param  array<string, string>  $brandNames  by brand id
     * @param  array<string, array<int, array<string, mixed>>>  $categoriesByBrand  Resources' slot options, opaque to this module (ADR-0004)
     */
    public static function ofQuota(Quota $quota, array $brandNames, array $categoriesByBrand): self
    {
        $category = collect($categoriesByBrand[$quota->brand_id] ?? [])
            ->firstWhere('id', $quota->resource_type_id);

        return new self(
            id: $quota->getKey(),
            name: $quota->name,
            brandId: $quota->brand_id,
            brandName: $brandNames[$quota->brand_id] ?? '—',
            resourceTypeId: $quota->resource_type_id,
            categoryName: $category['name'] ?? null,
            capacity: $quota->capacity,
            consumed: $quota->consumed,
            remaining: $quota->remaining(),
            typeNames: array_values($quota->registrationTypes->pluck('name')->all()),
        );
    }
}
