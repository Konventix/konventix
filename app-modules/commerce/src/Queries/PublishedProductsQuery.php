<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\Product;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The public shop's products (ADR-0047): one brand's, published, with their
 * variants. A visitor reads as the `commerce:public` system actor and a
 * signed-in person as themselves — the same rows, so the visibility rule
 * lives here and nowhere else (spec D2). Argument `[0]` is the brand the shop
 * page resolved from its host; the ordinary brand scope (ADR-0010) stays in
 * force underneath, so a brand id that is not the host's reads nothing.
 * `published()` is "has a `published_at` that is not in the future". The
 * variants and the category (F5a, the heading the shop groups under) come
 * along.
 *
 * @implements Query<Product>
 */
final class PublishedProductsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Product::query()
            ->forBrand((string) ($arguments[0] ?? ''))
            ->published()
            ->with(['variants', 'category']);
    }
}
