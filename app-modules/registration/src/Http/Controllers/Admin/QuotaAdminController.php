<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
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
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;

/**
 * Operator console: quotas (ADR-0029). A quota is a standalone entity shared
 * by several types (ADR-0005), which is exactly why it gets its own screen
 * rather than a field on the type form.
 *
 * The list shows which types draw on each quota, because "how many places are
 * left" is only answerable together with "for whom".
 *
 * The category select (design §12b, #282) reads no `resource_types` row
 * itself (ADR-0004): Resources' `registration.quota-form.categories` slot is
 * the only source, resolved per brand the way `RegistrationTypeAdminController`
 * resolves its own seating-fields slot — with that brand set in context, since
 * `SlotRegistry` gates a gateable module on it and the admin host resolves
 * none.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class QuotaAdminController
{
    use HasDataTableQuery;

    public function __construct(private readonly SlotRegistry $slots) {}

    public function index(Request $request, ConsoleScope $scope): Response
    {
        Gate::authorize(Permission::ManageQuotas->value);

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'capacity', 'consumed'], default: 'name');

        // D-SEL-01: the brand filter defaults from the console selection.
        $brand = $this->resolveBrandFilter($request);

        $quotas = Quota::withoutBrandScope()
            ->when($brand !== null, fn ($query) => $query->forBrand($brand))
            ->when($request->filled('search'), function ($query) use ($request): void {
                $query->where('name', 'ilike', '%'.$request->string('search')->trim().'%');
            })
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        $brands = $scope->brands();
        $brandNames = $scope->brandNames();
        $categoriesByBrand = $this->categoriesByBrand($brands);

        /** @var list<string> $quotaIds */
        $quotaIds = array_values($quotas->getCollection()->pluck('id')->all());
        $typeNames = $this->typeNamesByQuota($quotaIds);

        return Inertia::render('admin/quotas/Index', [
            'quotas' => $quotas->through(function (Quota $quota) use ($brandNames, $categoriesByBrand, $typeNames): array {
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
                    'typeNames' => $typeNames[$quota->getKey()] ?? [],
                ];
            }),
            'brands' => $scope->brandOptions(),
            'categoriesByBrand' => $categoriesByBrand,
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand]),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        Gate::authorize(Permission::ManageQuotas->value);

        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];

        $dispatcher->dispatch(CreateQuota::class, $brandId, QuotaData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Quota created.')]);

        return back();
    }

    public function update(Request $request, string $quota, ActionDispatcher $dispatcher): RedirectResponse
    {
        Gate::authorize(Permission::ManageQuotas->value);

        /** @var Quota $model */
        $model = Quota::withoutBrandScope()->findOrFail($quota);

        $dispatcher->dispatch(UpdateQuota::class, $model, QuotaData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Quota saved.')]);

        return back();
    }

    /**
     * Which types draw on each quota, in one query for the whole page — a
     * per-row relation load would both N+1 and re-apply `BrandScope` on the
     * related model, which reads zero rows on the admin host (.ai/rules).
     *
     * @param  list<string>  $quotaIds
     * @return array<string, list<string>>
     */
    private function typeNamesByQuota(array $quotaIds): array
    {
        if ($quotaIds === []) {
            return [];
        }

        return RegistrationType::withoutBrandScope()
            ->join('registration_type_quota as link', 'link.registration_type_id', '=', 'registration_types.id')
            ->whereIn('link.quota_id', $quotaIds)
            ->orderBy('registration_types.name')
            ->get(['registration_types.name', 'link.quota_id'])
            ->groupBy('quota_id')
            ->map(fn ($rows): array => array_values($rows->pluck('name')->all()))
            ->all();
    }

    /**
     * The quota form's category options, per brand — one slot resolution
     * per brand rather than per quota, mirroring how `brands` above is
     * already fetched once for the whole page. Never a direct
     * `resource_types` query (ADR-0004): Resources' own slot closure is the
     * only source, resolved with each brand set in context so the
     * contribution's query scopes itself to it.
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
