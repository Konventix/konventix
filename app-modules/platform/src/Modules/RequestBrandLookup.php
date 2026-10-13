<?php

declare(strict_types=1);

namespace Konventix\Platform\Modules;

use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\CachedRows;
use Konventix\Platform\Models\Brand;

/**
 * Remembers the brands `ModuleGate::isActiveForBrand()` already loaded, for
 * one request or job. Bound as scoped (not singleton), so a long-lived Octane
 * worker starts every request with an empty memo and never serves a brand
 * that was deleted or changed since.
 *
 * A console list asks the same question for the same few brands on every row
 * of a page; this keeps that to one query per brand.
 */
final class RequestBrandLookup
{
    /** @var array<string, Brand> */
    private array $brands = [];

    public function __construct(
        private readonly CachedRows $rows,
        private readonly BrandContext $context,
    ) {}

    public function find(string $brandId): ?Brand
    {
        // The request's own brand is already in memory, operator included.
        $current = $this->context->current();

        if ($current !== null && (string) $current->getKey() === $brandId) {
            return $current;
        }

        // Only a hit is remembered: a brand created a moment later in the
        // same request (a test, an import) must not read as missing.
        return $this->brands[$brandId] ??= $this->rows->brand($brandId);
    }
}
