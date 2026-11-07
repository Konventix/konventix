<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\DeleteProduct;
use Konventix\Commerce\Actions\SaveProduct;
use Konventix\Commerce\Data\CommerceProductListData;
use Konventix\Commerce\Data\ProductData;
use Konventix\Commerce\Data\ProductVariantData;
use Konventix\Commerce\Data\SaveProductData;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Queries\ManagedProductsQuery;
use Konventix\Commerce\Queries\ProductsQuery;
use Konventix\Commerce\Queries\ProductVariantsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;

/**
 * A brand's shop catalogue through the token API (#744): the console's
 * `ProductAdminController` over the same Queries and Actions. Reads are
 * `ProductsQuery` / `ProductVariantsQuery` (`commerce.view-products`), writes
 * `SaveProduct` / `DeleteProduct` (`commerce.manage-products`); a product is
 * found inside the path's brand, so another brand's product is a 404, and the
 * write finders ask the write capability first (403 before 404).
 *
 * A save is a full replace, as the console's form is: send every field and the
 * whole variant list (a variant left out is deleted unless an order refers to
 * it).
 */
final class ProductApiController
{
    #[Endpoint(
        summary: 'List the products of the brand',
        errors: ['validation_failed'],
        query: ['search' => 'string', 'event' => 'string', 'category' => 'string', 'published' => 'bool', 'limit' => 'int', 'cursor' => 'string'],
    )]
    #[Returns(list: true, data: CommerceProductListData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'event' => ['nullable', 'ulid'],
            'category' => ['nullable', 'ulid'],
            'published' => ['nullable', 'boolean'],
        ]);

        $page = $dispatcher->query(ProductsQuery::class, [$this->brandId($request)])
            ->when(isset($filters['search']), function (Builder $query) use ($filters): void {
                $term = '%'.trim((string) $filters['search']).'%';
                $query->where(fn (Builder $inner) => $inner->where('name', 'ilike', $term)->orWhere('slug', 'ilike', $term));
            })
            // A product without an event is sold at every event of its brand, so an event filter keeps those too.
            ->when(isset($filters['event']), fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->where('event_id', $filters['event'])->orWhereNull('event_id'),
            ))
            ->when(isset($filters['category']), fn (Builder $query) => $query->where('category_id', $filters['category']))
            ->when(array_key_exists('published', $filters) && $filters['published'] !== null, fn (Builder $query) => $request->boolean('published')
                ? $query->whereNotNull('published_at')
                : $query->whereNull('published_at'))
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Product $product): array => CommerceProductListData::ofModel($product)->toArray());
    }

    #[Endpoint(summary: 'One product with its variants and the stock left of each')]
    #[Returns(data: ProductData::class)]
    public function show(Request $request, string $product, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->product($request, $dispatcher, $product);

        return response()->json(['data' => $this->data($request, $dispatcher, $model)]);
    }

    #[Endpoint(summary: 'List the variants of a product, with the stock left of each')]
    #[Returns(list: true, data: ProductVariantData::class)]
    public function variants(Request $request, string $product, ActionDispatcher $dispatcher): JsonResponse
    {
        $items = array_map(
            fn (ProductVariant $variant): array => ProductVariantData::ofModel($variant)->toArray(),
            $dispatcher->query(ProductVariantsQuery::class, $this->product($request, $dispatcher, $product))->get()->all(),
        );

        return response()->json(['data' => $items, 'meta' => ['count' => count($items)], 'links' => ['next' => null]]);
    }

    #[Endpoint(summary: 'Create a product with its variants', errors: ['validation_failed'], request: SaveProductData::class)]
    #[Returns(data: ProductData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        // The write capability first: a token without it gets 403 before validation.
        $dispatcher->query(ManagedProductsQuery::class, []);

        /** @var Product $product */
        $product = $dispatcher->dispatch(SaveProduct::class, $this->brand($request), null, SaveProductData::validateAndCreate($request->all()));

        return response()->json(['data' => $this->data($request, $dispatcher, $product)], 201);
    }

    #[Endpoint(summary: 'Replace a product and its variants', errors: ['validation_failed'], request: SaveProductData::class)]
    #[Returns(data: ProductData::class)]
    public function update(Request $request, string $product, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->managed($request, $dispatcher, $product);
        $saved = $dispatcher->dispatch(SaveProduct::class, $this->brand($request), $model, SaveProductData::validateAndCreate($request->all()));

        return response()->json(['data' => $this->data($request, $dispatcher, $saved)]);
    }

    #[Endpoint(summary: 'Delete a product no order refers to', errors: ['validation_failed'], noContent: true)]
    public function destroy(Request $request, string $product, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteProduct::class, $this->managed($request, $dispatcher, $product));

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function data(Request $request, ActionDispatcher $dispatcher, Product $product): array
    {
        return ProductData::ofModel($product, $this->brand($request)->name, $dispatcher->query(ProductVariantsQuery::class, $product)->get())->toArray();
    }

    private function product(Request $request, ActionDispatcher $dispatcher, string $id): Product
    {
        abort_unless(Str::isUlid($id), 404);

        /** @var Product $product */
        $product = $dispatcher->query(ProductsQuery::class, [$this->brandId($request)])->whereKey($id)->firstOrFail();

        return $product;
    }

    /** With the write capability: a view-only token is told 403 before any 404. */
    private function managed(Request $request, ActionDispatcher $dispatcher, string $id): Product
    {
        abort_unless(Str::isUlid($id), 404);

        /** @var Product $product */
        $product = $dispatcher->query(ManagedProductsQuery::class, [$this->brandId($request)])->whereKey($id)->firstOrFail();

        return $product;
    }

    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        return $brand;
    }

    private function brandId(Request $request): string
    {
        return (string) $this->brand($request)->getKey();
    }
}
