<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\DeleteProductCategory;
use Konventix\Commerce\Actions\SaveProductCategory;
use Konventix\Commerce\Data\ProductCategoryData;
use Konventix\Commerce\Data\ProductCategoryRowData;
use Konventix\Commerce\Data\SaveProductCategoryData;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Queries\ManagedProductCategoriesQuery;
use Konventix\Commerce\Queries\ProductCategoriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: a brand's shop categories (F5a, D-COM-33). Route
 * middleware already requires the admin host, auth and
 * `platform.access-admin`.
 *
 * Dispatcher-only (ADR-0015) and gated exactly like the products: reads go
 * through `ProductCategoriesQuery` (`commerce.view-products`), writes through
 * `SaveProductCategory` and `DeleteProductCategory`
 * (`commerce.manage-products`), and the finders of the write endpoints use
 * `ManagedProductCategoriesQuery`, so a person who may only view is told 403
 * before any 404. Categories are brand-owned (ADR-0010); the admin host
 * hardens `BrandScope` to zero rows (ADR-0029), so the Queries escape it and
 * the product count escapes it per relation (`app-modules-src.md`).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class ProductCategoryAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): Response
    {
        // The Query first: it is the capability check, so 403 comes before
        // anything else about the request is looked at.
        $rows = $dispatcher->query(ProductCategoriesQuery::class, $scope->brandIds());

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['position', 'name', 'updated_at'], default: 'position');
        $brandId = $this->resolveBrandFilter($request);
        $brandNames = $scope->brandNames();

        $categories = $rows
            ->reorder()
            ->withCount(['products' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.$request->string('search')->trim().'%';
                $query->where(fn ($inner) => $inner->where('name', 'ilike', $term)->orWhere('slug', 'ilike', $term));
            })
            ->when($brandId !== null, fn ($query) => $query->forBrand($brandId))
            ->orderBy($sort['column'], $sort['direction'])
            ->when($sort['column'] !== 'name', fn ($query) => $query->orderBy('name'))
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('admin/product-categories/Index', [
            'categories' => $categories->through(fn (ProductCategory $category): array => (new ProductCategoryRowData(
                id: $category->getKey(),
                name: $category->name,
                slug: $category->slug,
                brandName: $brandNames[$category->brand_id] ?? '—',
                position: $category->position,
                productCount: (int) $category->getAttribute('products_count'),
                defaultPreOrderDeadlineAt: $category->default_pre_order_deadline_at?->toIso8601String(),
            ))->toArray()),
            'brands' => $this->brandOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brandId]),
        ]);
    }

    /**
     * Creation resolves the brand from the console's own selection —
     * `SaveProductCategoryData` carries no brand, so an operator must have
     * one picked in the shell before a "New category" submission can land.
     */
    public function store(SaveProductCategoryData $data, ActionDispatcher $dispatcher, ConsoleSelection $selection, ConsoleScope $scope): RedirectResponse
    {
        // The write capability, asked before the brand selection is looked
        // at: the empty brand list reads nothing; the call *is* the check.
        $dispatcher->query(ManagedProductCategoriesQuery::class, []);

        $brand = $selection->brandId() === null ? null : $scope->brand($selection->brandId());

        if ($brand === null) {
            throw ValidationException::withMessages(['brand' => __('Pick a brand in the console shell first.')]);
        }

        /** @var ProductCategory $category */
        $category = $dispatcher->dispatch(SaveProductCategory::class, $brand, null, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category created.')]);

        return to_route('admin.product-categories.edit', $category->getKey());
    }

    public function edit(string $category, ActionDispatcher $dispatcher, ConsoleScope $scope): Response
    {
        /** @var ProductCategory|null $model */
        $model = $dispatcher->query(ProductCategoriesQuery::class, $scope->brandIds())
            ->withCount(['products' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->find($category);

        abort_if($model === null, 404);

        $brand = $scope->brand($model->brand_id) ?? abort(404);

        return Inertia::render('admin/product-categories/Edit', [
            'category' => ProductCategoryData::ofModel($model, $brand->name, (int) $model->getAttribute('products_count'))->toArray(),
        ]);
    }

    public function update(string $category, SaveProductCategoryData $data, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findManagedCategory($dispatcher, $scope, $category);
        $brand = $scope->brand($model->brand_id) ?? abort(404);

        $dispatcher->dispatch(SaveProductCategory::class, $brand, $model, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category saved.')]);

        return to_route('admin.product-categories.edit', $model->getKey());
    }

    public function destroy(string $category, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(DeleteProductCategory::class, $this->findManagedCategory($dispatcher, $scope, $category));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category deleted.')]);

        return to_route('admin.product-categories.index');
    }

    /** The category inside the console scope, found with the write capability; 404 for any other. */
    private function findManagedCategory(ActionDispatcher $dispatcher, ConsoleScope $scope, string $category): ProductCategory
    {
        /** @var ProductCategory|null $model */
        $model = $dispatcher->query(ManagedProductCategoriesQuery::class, $scope->brandIds())->find($category);

        abort_if($model === null, 404);

        return $model;
    }
}
