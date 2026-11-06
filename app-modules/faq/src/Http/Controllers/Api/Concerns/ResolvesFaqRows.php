<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Providers\FaqServiceProvider;
use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Faq\Queries\FaqEntriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Finding the FAQ rows of a `/v1` path (#750): through the console's own
 * Queries, narrowed to the path's brand, so a token without
 * `faq.manage-entries` is a 403 first and another brand's row, or a key that is
 * no ULID, a 404. Reads honour the module gate like the writes (which the
 * Actions refuse with a 403).
 */
trait ResolvesFaqRows
{
    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        abort_unless(app(ModuleGate::class)->isActiveForBrand(FaqServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return $brand;
    }

    private function category(Request $request, ActionDispatcher $dispatcher, string $key): FaqCategory
    {
        $brandId = (string) $this->brand($request)->getKey();
        $query = $dispatcher->query(FaqCategoriesQuery::class, [$brandId]);
        abort_unless(Str::isUlid($key), 404);

        return $query->whereKey($key)->firstOrFail();
    }

    private function entry(Request $request, ActionDispatcher $dispatcher, string $key): FaqEntry
    {
        $brandId = (string) $this->brand($request)->getKey();
        $query = $dispatcher->query(FaqEntriesQuery::class, [$brandId]);
        abort_unless(Str::isUlid($key), 404);

        return $query->whereKey($key)->with('category')->firstOrFail();
    }
}
