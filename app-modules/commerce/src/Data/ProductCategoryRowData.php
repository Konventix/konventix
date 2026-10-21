<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the categories index (F5a): the fields the list shows, not the
 * full editable shape {@see ProductCategoryData} carries.
 */
#[TypeScript]
final class ProductCategoryRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $brandName,
        public readonly int $position,
        public readonly int $productCount,
        /** ISO-8601 instant; rendered in the reader's zone and the operator's format. */
        public readonly ?string $defaultPreOrderDeadlineAt,
    ) {}
}
