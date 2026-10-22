<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\DeleteProduct;
use Konventix\Commerce\Actions\SaveProduct;
use Konventix\Commerce\Data\PickupPointStatusData;
use Konventix\Commerce\Data\ProductData;
use Konventix\Commerce\Data\ProductRowData;
use Konventix\Commerce\Data\SaveProductData;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\PriceDisplay;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Commerce\Fulfillment\OperatorPickupAddress;
use Konventix\Commerce\Fulfillment\PickupPointResolution;
use Konventix\Commerce\Fulfillment\PickupPoints;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Queries\ManagedProductsQuery;
use Konventix\Commerce\Queries\ProductCategoriesQuery;
use Konventix\Commerce\Queries\ProductsQuery;
use Konventix\Commerce\Queries\ProductVariantsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: a brand's shop catalogue (ADR-0047, Task 7). Route
 * middleware already requires the admin host, auth and
 * `platform.access-admin`.
 *
 * Dispatcher-only (ADR-0015, spec §3.1): reads go through `ProductsQuery`
 * and `ProductVariantsQuery` (capability `ViewProducts`), writes through
 * `SaveProduct` and `DeleteProduct`; the finders of the write endpoints use
 * `ManagedProductsQuery`, which asks `ManageProducts` first, so a person who
 * may only view is told 403 before any 404. Products and variants are
 * brand-owned (ADR-0010); the admin host hardens `BrandScope` to zero rows
 * (ADR-0029), so the Queries escape it deliberately.
 */
#[ConsoleSelectionClass(SelectionClass::EventBound)]
class ProductAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, ConsoleEventSources $events): Response
    {
        // The Query first: it is the capability check, so 403 comes before
        // anything else about the request is looked at.
        $rows = $dispatcher->query(ProductsQuery::class, $scope->brandIds());

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'published_at', 'updated_at'], default: 'name');
        // D-SEL-01: brand and event default from the console selection. A
        // product without an event is sold at every event of its brand, so an
        // event filter keeps those too.
        $brandId = $this->resolveBrandFilter($request);
        $eventId = $this->resolveEventFilter($request, $brandId);

        $brandNames = $scope->brandNames();

        $products = $rows
            ->with('category')
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.$request->string('search')->trim().'%';
                $query->where(fn ($inner) => $inner->where('name', 'ilike', $term)->orWhere('slug', 'ilike', $term));
            })
            ->when($brandId !== null, fn ($query) => $query->forBrand($brandId))
            ->when($eventId !== null, fn ($query) => $query->where(
                fn ($inner) => $inner->where('event_id', $eventId)->orWhereNull('event_id'),
            ))
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('admin/products/Index', [
            'products' => $products->through(fn (Product $product): array => (new ProductRowData(
                id: $product->getKey(),
                name: $product->name,
                slug: $product->slug,
                brandName: $brandNames[$product->brand_id] ?? '—',
                unitAmountNet: $product->unit_amount_net,
                priceDisplay: $product->price_display,
                published: $product->published_at !== null,
                // ISO 8601 with the offset (#243): the table renders it in the
                // reader's own zone and the operator's format.
                updatedAt: $product->updated_at?->toIso8601String(),
                categoryName: $product->category?->name,
            ))->toArray()),
            'brands' => $this->brandOptions(),
            // Commerce has no event read model of its own, so the filter's
            // options come from the platform's event sources, the same list
            // the selection bar offers.
            'events' => array_map(
                fn (array $event): array => ['id' => $event['id'], 'name' => $event['name']],
                $events->eventsFor($brandId),
            ),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brandId, 'event' => $eventId]),
        ]);
    }

    /**
     * Creation resolves the brand from the console's own selection —
     * `SaveProductData` carries no `brandId` field, so an operator must have
     * one picked in the shell before a "New product" submission can land
     * anywhere.
     */
    public function store(SaveProductData $data, ActionDispatcher $dispatcher, ConsoleSelection $selection, ConsoleScope $scope): RedirectResponse
    {
        $this->requireManageProducts($dispatcher);

        $brand = $selection->brandId() === null ? null : $scope->brand($selection->brandId());

        if ($brand === null) {
            throw ValidationException::withMessages(['brand' => __('Pick a brand in the console shell first.')]);
        }

        /** @var Product $product */
        $product = $dispatcher->dispatch(SaveProduct::class, $brand, null, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Product created.')]);

        return to_route('admin.products.edit', $product->getKey());
    }

    public function edit(
        string $product,
        ActionDispatcher $dispatcher,
        MediaLibrary $library,
        ConsoleEventSources $events,
        ConsoleScope $scope,
        PickupPoints $pickupPoints,
        OperatorPickupAddress $pickupAddress,
    ): Response {
        /** @var Product|null $model */
        $model = $dispatcher->query(ProductsQuery::class, $scope->brandIds())->find($product);

        abort_if($model === null, 404);

        $brand = $scope->brand($model->brand_id) ?? abort(404);

        $variants = $dispatcher->query(ProductVariantsQuery::class, $model)->get();
        $brandEvents = $events->hasAny() ? $events->eventsFor($brand->getKey()) : [];
        $resolutions = $pickupPoints->forEvents($brand->getKey(), array_column($brandEvents, 'id'));

        return Inertia::render('admin/products/Edit', [
            'product' => ProductData::ofModel($model, $brand->name, $variants)->toArray(),
            'taxClasses' => array_map(fn (TaxClass $case): string => $case->value, TaxClass::cases()),
            'priceDisplays' => array_map(fn (PriceDisplay $case): string => $case->value, PriceDisplay::cases()),
            'ageRestrictions' => array_map(fn (AgeRestriction $case): string => $case->value, AgeRestriction::cases()),
            // F5a: the product's own brand's categories, in shop order.
            'categories' => $dispatcher->query(ProductCategoriesQuery::class, [$model->brand_id])->get()
                ->map(fn (ProductCategory $category): array => ['id' => $category->getKey(), 'name' => $category->name])
                ->values()
                ->all(),
            'media' => $library->pickableImages($brand->getKey()),
            'events' => $brandEvents,
            // F5b (D-COM-25, D-COM-28): how each event of the brand stands
            // for pickup at the event — the editor warns when the chosen
            // event has none or several — and where `pickup` is collected.
            'fulfillmentTypes' => array_map(fn (FulfillmentType $case): array => ['value' => $case->value, 'selectable' => $case->isSelectable()], FulfillmentType::cases()),
            'pickupPoints' => array_map(
                fn (string $eventId, PickupPointResolution $resolution): array => PickupPointStatusData::ofResolution($eventId, $resolution)->toArray(),
                array_keys($resolutions),
                array_values($resolutions),
            ),
            'pickupAddress' => $pickupAddress->linesFor($brand->getKey()),
        ]);
    }

    public function update(string $product, SaveProductData $data, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findManagedProduct($dispatcher, $scope, $product);
        $brand = $scope->brand($model->brand_id) ?? abort(404);

        $dispatcher->dispatch(SaveProduct::class, $brand, $model, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Product saved.')]);

        return to_route('admin.products.edit', $model->getKey());
    }

    public function destroy(string $product, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(DeleteProduct::class, $this->findManagedProduct($dispatcher, $scope, $product));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Product deleted.')]);

        return to_route('admin.products.index');
    }

    /**
     * The write capability, asked before the brand selection is looked at: a
     * person without it gets 403 where the gate used to answer. The empty
     * brand list reads nothing; the call *is* the check.
     */
    private function requireManageProducts(ActionDispatcher $dispatcher): void
    {
        $dispatcher->query(ManagedProductsQuery::class, []);
    }

    /** The product inside the console scope, found with the write capability; 404 for any other. */
    private function findManagedProduct(ActionDispatcher $dispatcher, ConsoleScope $scope, string $product): Product
    {
        /** @var Product|null $model */
        $model = $dispatcher->query(ManagedProductsQuery::class, $scope->brandIds())->find($product);

        abort_if($model === null, 404);

        return $model;
    }
}
