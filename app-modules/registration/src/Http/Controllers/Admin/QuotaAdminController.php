<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Registration\Actions\CreateQuota;
use Konventix\Registration\Actions\UpdateQuota;
use Konventix\Registration\Data\QuotaData;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Queries\QuotaQuery;
use Konventix\Registration\Queries\QuotasAdminQuery;

/**
 * Operator console: quotas (ADR-0029). A quota is a standalone entity shared
 * by several types (ADR-0005), which is exactly why it gets its own screen
 * rather than a field on the type form.
 *
 * ADR-0015 (addendum §2.3): the list reads through `QuotasAdminQuery` (with
 * the types drawing on each quota), the save finds its quota through
 * `QuotaQuery` (both `manage-quotas`), the writes go through the dispatcher.
 *
 * The category select (design §12b, #282) reads no `resource_types` row
 * itself (ADR-0004): Resources' `registration.quota-form.categories` slot is
 * the only source, resolved per brand with that brand set in context, since
 * `SlotRegistry` gates a gateable module on it and the admin host resolves
 * none.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class QuotaAdminController
{
    use HasDataTableQuery;

    public function __construct(private readonly SlotRegistry $slots) {}

    public function index(Request $request, ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'capacity', 'consumed'], default: 'name');

        // D-SEL-01: the brand filter defaults from the console selection.
        $brand = $this->resolveBrandFilter($request);

        $quotas = $dispatcher->query(
            QuotasAdminQuery::class,
            $brand === null ? $scope->brandIds() : [$brand],
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
        )
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        $brandNames = $scope->brandNames();
        $categoriesByBrand = $this->categoriesByBrand($scope->brands());

        return Inertia::render('admin/quotas/Index', [
            'quotas' => $quotas->through(function (Quota $quota) use ($brandNames, $categoriesByBrand): array {
                $category = collect($categoriesByBrand[$quota->brand_id] ?? [])
                    ->firstWhere('id', $quota->resource_type_id);

                return [
                    'id' => $quota->getKey(),
                    'name' => $quota->name,
                    'brandId' => $quota->brand_id,
                    'brandName' => $brandNames[$quota->brand_id] ?? '—',
                    'resourceTypeId' => $quota->resource_type_id,
                    'categoryName' => $category['name'] ?? null,
                    'capacity' => $quota->capacity,
                    'consumed' => $quota->consumed,
                    'remaining' => $quota->remaining(),
                    'typeNames' => array_values($quota->registrationTypes->pluck('name')->all()),
                ];
            }),
            'brands' => $scope->brandOptions(),
            'categoriesByBrand' => $categoriesByBrand,
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand]),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];

        $dispatcher->dispatch(CreateQuota::class, $brandId, QuotaData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Quota created.')]);

        return back();
    }

    public function update(Request $request, string $quota, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $dispatcher->query(QuotaQuery::class, $scope->brandIds())->whereKey($quota)->firstOrFail();

        $dispatcher->dispatch(UpdateQuota::class, $model, QuotaData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Quota saved.')]);

        return back();
    }

    /**
     * The quota form's category options, per brand — one slot resolution
     * per brand rather than per quota. Never a direct `resource_types` query
     * (ADR-0004): Resources' own slot closure is the only source, resolved
     * with each brand set in context so the contribution's query scopes
     * itself to it.
     *
     * The slot's props are opaque cross-module data (`SlotRegistry::for()`
     * types them `array<string, mixed>`, ADR-0004) — the `{id, name,
     * eventName}` shape is a contract with Resources' own closure, not
     * something this module's static types can verify.
     *
     * @param  Collection<int, Brand>  $brands
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function categoriesByBrand(Collection $brands): array
    {
        $context = app(BrandContext::class);

        return $brands
            ->mapWithKeys(fn (Brand $brand): array => [
                $brand->getKey() => $context->withBrand(
                    $brand,
                    fn (): array => $this->slots
                        ->for('registration.quota-form.categories')
                        ->pluck('props.categories')
                        ->first() ?? [],
                ),
            ])
            ->all();
    }
}
