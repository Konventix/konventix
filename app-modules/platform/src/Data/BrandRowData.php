<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Data\Concerns\OfModels;
use Konventix\Platform\Models\Brand;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's brand list. The model's `domains` relation must be
 * loaded.
 */
#[TypeScript]
final class BrandRowData extends Data
{
    use OfModels;

    /**
     * @param  list<string>  $hosts
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly array $hosts,
    ) {}

    public static function ofModel(Brand $brand): self
    {
        return new self((string) $brand->getKey(), $brand->name, $brand->slug, array_values(array_map(strval(...), $brand->domains->pluck('host')->all())));
    }
}
