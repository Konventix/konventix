<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Data\Concerns\OfModels;
use Konventix\Platform\Models\Brand;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A brand in a console brand picker: its id and name, nothing else.
 */
#[TypeScript]
final class BrandOptionData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}

    public static function ofModel(Brand $brand): self
    {
        return new self((string) $brand->getKey(), $brand->name);
    }
}
