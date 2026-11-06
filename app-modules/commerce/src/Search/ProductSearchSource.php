<?php

declare(strict_types=1);

namespace Konventix\Commerce\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Queries\ProductsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Products in the console search (#677): name and slug, read through the
 * products list's `ProductsQuery` (`commerce.view-products`), which is also
 * what the edit page reads, so every hit opens. A hit shows the name, the slug
 * and category, and whether it is published, as the list does. A product
 * without an event is sold at every event of its brand, so an event pick keeps
 * those, as the list's event filter does.
 */
final class ProductSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'commerce';
    }

    public function type(): string
    {
        return 'product';
    }

    public function query(): string
    {
        return ProductsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(ProductsQuery::class, $request->brandIds),
            $request->term,
            ['products.name', 'products.slug'],
        )
            ->with('category')
            ->when($request->eventId !== null, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->where('products.event_id', $request->eventId)->orWhereNull('products.event_id'),
            ))
            ->orderBy('products.name')
            ->limit($request->limit)
            ->get();

        $label = __('Products');
        $results = [];

        /** @var Product $product */
        foreach ($rows as $product) {
            $published = $product->published_at !== null;

            $results[] = new SearchResult(
                id: (string) $product->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $product->name,
                url: route('admin.products.edit', $product->getKey(), absolute: false),
                subtitle: BrandLabel::subtitle([$product->slug, $product->category?->name], (string) $product->brand_id),
                badge: $published ? __('Published') : __('Draft'),
                badgeState: $published ? SearchResult::STATE_OK : null,
                exact: $product->getKey() === Str::lower($request->term) || strcasecmp($product->slug, $request->term) === 0,
            );
        }

        return $results;
    }
}
