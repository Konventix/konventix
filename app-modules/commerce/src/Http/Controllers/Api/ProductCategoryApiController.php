<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\DeleteProductCategory;
use Konventix\Commerce\Actions\SaveProductCategory;
use Konventix\Commerce\Data\ProductCategoryData;
use Konventix\Commerce\Data\SaveProductCategoryData;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Queries\ManagedProductCategoriesQuery;
use Konventix\Commerce\Queries\ProductCategoriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * A brand's shop categories through the token API (#744, F5a, D-COM-33): the
 * console's `ProductCategoryAdminController` over the same Queries and Actions,
 * under the products' own capabilities (`commerce.view-products` to read,
 * `commerce.manage-products` to write). A category of another brand is a 404;
 * deleting one that still holds products is refused (422).
 */
final class ProductCategoryApiController
{
    #[Endpoint(summary: 'List the shop categories of the brand, in shop order', query: ['limit' => 'int', 'cursor' => 'string'])]
    #[Returns(list: true, data: ProductCategoryData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);

        $page = $this->withCount($dispatcher->query(ProductCategoriesQuery::class, [(string) $brand->getKey()]))
            ->reorder()
            ->orderBy('position')
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (ProductCategory $category): array => $this->data($category, $brand));
    }

    #[Endpoint(summary: 'One shop category with the number of products in it')]
    #[Returns(data: ProductCategoryData::class)]
    public function show(Request $request, string $category, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);
        abort_unless(Str::isUlid($category), 404);

        $model = $this->withCount($dispatcher->query(ProductCategoriesQuery::class, [(string) $brand->getKey()]))->whereKey($category)->firstOrFail();

        return response()->json(['data' => $this->data($model, $brand)]);
    }

    #[Endpoint(summary: 'Create a shop category', errors: ['validation_failed'], request: SaveProductCategoryData::class)]
    #[Returns(data: ProductCategoryData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        // The write capability first: a token without it gets 403 before validation.
        $dispatcher->query(ManagedProductCategoriesQuery::class, []);
        $brand = $this->brand($request);

        /** @var ProductCategory $category */
        $category = $dispatcher->dispatch(SaveProductCategory::class, $brand, null, SaveProductCategoryData::validateAndCreate($request->all()));

        return response()->json(['data' => $this->data($category, $brand)], 201);
    }

    #[Endpoint(summary: 'Replace a shop category', errors: ['validation_failed'], request: SaveProductCategoryData::class)]
    #[Returns(data: ProductCategoryData::class)]
    public function update(Request $request, string $category, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);

        /** @var ProductCategory $saved */
        $saved = $dispatcher->dispatch(SaveProductCategory::class, $brand, $this->managed($brand, $dispatcher, $category), SaveProductCategoryData::validateAndCreate($request->all()));

        return response()->json(['data' => $this->data($saved, $brand)]);
    }

    #[Endpoint(summary: 'Delete a shop category that holds no products', errors: ['validation_failed'], noContent: true)]
    public function destroy(Request $request, string $category, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteProductCategory::class, $this->managed($this->brand($request), $dispatcher, $category));

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function data(ProductCategory $category, Brand $brand): array
    {
        // A category just saved carries no count: ask for it, escaping the brand scope per relation (as the console does).
        $count = array_key_exists('products_count', $category->getAttributes())
            ? (int) $category->getAttribute('products_count')
            : $category->products()->withoutGlobalScope(BrandScope::class)->count();

        return ProductCategoryData::ofModel($category, $brand->name, $count)->toArray();
    }

    /**
     * @param  Builder<ProductCategory>  $query
     * @return Builder<ProductCategory>
     */
    private function withCount($query)
    {
        return $query->withCount(['products' => fn ($products) => $products->withoutGlobalScope(BrandScope::class)]);
    }

    /** With the write capability: a view-only token is told 403 before any 404. */
    private function managed(Brand $brand, ActionDispatcher $dispatcher, string $id): ProductCategory
    {
        abort_unless(Str::isUlid($id), 404);

        /** @var ProductCategory $category */
        $category = $dispatcher->query(ManagedProductCategoriesQuery::class, [(string) $brand->getKey()])->whereKey($id)->firstOrFail();

        return $category;
    }

    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        return $brand;
    }
}
