<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Konventix\Platform\Models\Brand;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A brand as the support inbox's brand filter offers it.
 */
#[TypeScript]
final class SupportBrandOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}

    /**
     * @param  iterable<Brand>  $brands
     * @return list<self>
     */
    public static function ofBrands(iterable $brands): array
    {
        $options = [];

        foreach ($brands as $brand) {
            $options[] = new self((string) $brand->getKey(), $brand->name);
        }

        return $options;
    }
}
