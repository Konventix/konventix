<?php

declare(strict_types=1);

namespace Konventix\Compliance\Support;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorContext;

/**
 * Brand slugs of the operator the request resolved — how the token API names
 * brands (step-5 Task 6). Platform's `Brand` is the kernel's model, which a
 * module may read; it is read here so no controller reaches it statically.
 */
final class OperatorBrandSlugs
{
    public function idFor(string $slug): ?string
    {
        $id = Brand::query()
            ->where('operator_id', app(OperatorContext::class)->current()?->getKey())
            ->where('slug', $slug)
            ->value('id');

        return $id === null ? null : (string) $id;
    }

    public function slugOf(?string $brandId): ?string
    {
        if ($brandId === null) {
            return null;
        }

        $slug = Brand::query()->whereKey($brandId)->value('slug');

        return $slug === null ? null : (string) $slug;
    }

    /**
     * @param  list<string>  $brandIds
     * @return array<string, string> brand id => slug
     */
    public function slugsOf(array $brandIds): array
    {
        return Brand::query()->whereIn('id', $brandIds)->pluck('slug', 'id')->map(strval(...))->all();
    }
}
