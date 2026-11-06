<?php

declare(strict_types=1);

namespace Konventix\Commerce\Search;

use Illuminate\Support\Str;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Queries\ProductCategoriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Product categories in the console search (#677): name and slug, read
 * through the list's `ProductCategoriesQuery` (`commerce.view-products`, which
 * the edit page reads too). A hit shows the name, the slug and how many
 * products the category holds, as the list does. A category belongs to a
 * brand, not an event, so an event pick leaves it unchanged.
 */
final class ProductCategorySearchSource implements SearchSource
{
    public function module(): string
    {
        return 'commerce';
    }

    public function type(): string
    {
        return 'product-category';
    }

    public function query(): string
    {
        return ProductCategoriesQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(ProductCategoriesQuery::class, $request->brandIds),
            $request->term,
            ['product_categories.name', 'product_categories.slug'],
        )
            ->withCount(['products' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->limit($request->limit)
            ->get();

        $label = __('Product categories');
        $results = [];

        /** @var ProductCategory $category */
        foreach ($rows as $category) {
            $count = (int) $category->getAttribute('products_count');

            $results[] = new SearchResult(
                id: (string) $category->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $category->name,
                url: route('admin.product-categories.edit', $category->getKey(), absolute: false),
                subtitle: BrandLabel::subtitle([$category->slug], (string) $category->brand_id),
                snippet: trans_choice('{0} No products|{1} :count product|[2,*] :count products', $count, ['count' => $count]),
                exact: $category->getKey() === Str::lower($request->term) || strcasecmp($category->slug, $request->term) === 0,
            );
        }

        return $results;
    }
}
