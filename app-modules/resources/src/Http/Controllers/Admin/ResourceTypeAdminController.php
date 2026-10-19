<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;
use Konventix\Resources\Actions\CreateResourceType;
use Konventix\Resources\Actions\UpdateResourceType;
use Konventix\Resources\Data\ResourceTypeData;
use Konventix\Resources\Data\ResourceTypeRowData;
use Konventix\Resources\Enums\CapacityMode;
use Konventix\Resources\Enums\CategoryToken;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\ResourceTypesAdminQuery;
use Konventix\Resources\Support\ResourceTypeConsoleReader;

/**
 * Operator console: categories (design §8.1). A category is a
 * `ResourceType` (§4.1) — the console says "category" because that is what
 * a place, a grant and the picker call it.
 *
 * Runs on the admin host, where `BrandScope` hardens every brand-owned query
 * to zero rows (ADR-0029): categories are found through
 * `ResourceTypesAdminQuery` (capability and console scope, §5 #2), every write
 * is dispatched (ADR-0015), and what the page shows around them comes from
 * `ResourceTypeConsoleReader` — which reads this module's own window
 * projection, never Event's tables (ADR-0004).
 *
 * Every place count this controller shows the operator is the **bookable**
 * one (`Resource::scopeBookable()`: published, not blocked; deleted rows
 * are already excluded by the default query) — never a raw row count. A
 * seat category's ceiling becomes a hand-typed Registration quota capacity
 * (design §12b, #282), and a raw count would tell the operator to oversell
 * by however many places are still draft, blocked or unpublished.
 */
#[ConsoleSelectionClass(SelectionClass::EventBound)]
class ResourceTypeAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, ResourceTypeConsoleReader $reader): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'slug', 'sort_order', 'created_at'], default: 'name');
        // D-SEL-01: brand and event default from the console selection, `all`
        // clears one, an explicit value wins.
        $filters = [
            'brand' => $this->resolveBrandFilter($request),
        ];
        $filters['event'] = $this->resolveEventFilter($request, $filters['brand']);

        $types = $this->types($dispatcher, $scope)
            ->when($request->filled('search'), function ($query) use ($request): void {
                $query->where('name', 'ilike', '%'.$request->string('search')->trim().'%');
            })
            ->when($filters['brand'] !== null, fn ($query) => $query->forBrand($filters['brand']))
            ->when($filters['event'] !== null, fn ($query) => $query->where('event_id', $filters['event']))
            ->orderBy($sort['column'], $sort['direction'])
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();

        // Bookable, not raw: this is the number an operator reads off the
        // list to size a Registration quota.
        $figures = $reader->listFigures($types->getCollection(), $scope->brandIds());

        return Inertia::render('admin/resource-types/Index', [
            'types' => $types->through(fn (ResourceType $type): array => (new ResourceTypeRowData(
                id: (string) $type->getKey(),
                name: $type->name,
                slug: $type->slug,
                eventName: $figures['eventNames'][$type->event_id] ?? $type->event_id,
                mode: $type->mode,
                token: $type->token,
                symbol: $type->symbol,
                sortOrder: $type->sort_order,
                places: (int) ($figures['placeCounts'][$type->getKey()] ?? 0),
            ))->toArray()),
            'brands' => $this->brandOptions(),
            'events' => $reader->eventOptions($scope->brandIds()),
            'options' => $this->axisOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $this->types($dispatcher, $scope);

        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $type = $dispatcher->dispatch(CreateResourceType::class, $brandId, ResourceTypeData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category created.')]);

        return to_route('admin.resource-types.edit', $type->getKey());
    }

    public function edit(string $resourceType, ActionDispatcher $dispatcher, ConsoleScope $scope, ResourceTypeConsoleReader $reader): Response
    {
        $type = $this->find($dispatcher, $scope, $resourceType);

        $brand = $scope->brand($type->brand_id);

        return Inertia::render('admin/resource-types/Edit', [
            'type' => [
                'id' => (string) $type->getKey(),
                'brandName' => $brand->name ?? '—',
                ...ResourceTypeData::fromModel($type)->toArray(),
            ],
            'events' => $reader->eventOptions($scope->brandIds(), $type->brand_id),
            'options' => $this->axisOptions(),
            // Bookable, not raw — see the class docblock.
            'places' => $reader->bookablePlaces($type),
        ]);
    }

    public function update(Request $request, string $resourceType, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $type = $this->find($dispatcher, $scope, $resourceType);

        $dispatcher->dispatch(UpdateResourceType::class, $type, ResourceTypeData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category saved.')]);

        return to_route('admin.resource-types.edit', $type->getKey());
    }

    /**
     * The page's Query: the capability check of the console's categories and
     * the builder every finder narrows. Calling it first keeps the old order
     * on `store` — a role without `manage-resource-types` gets 403 before a
     * validation error — and logs the denial.
     *
     * @return Builder<ResourceType>
     */
    private function types(ActionDispatcher $dispatcher, ConsoleScope $scope): Builder
    {
        return $dispatcher->query(ResourceTypesAdminQuery::class, $scope->brandIds());
    }

    /**
     * 404 for a category outside the console scope (§5 #2): the console does
     * not confirm that a stranger's category exists.
     */
    private function find(ActionDispatcher $dispatcher, ConsoleScope $scope, string $resourceType): ResourceType
    {
        /** @var ResourceType */
        return $this->types($dispatcher, $scope)->findOrFail($resourceType);
    }

    /**
     * Every axis value the form may offer, from the enums themselves.
     *
     * @return array<string, list<string>>
     */
    private function axisOptions(): array
    {
        return [
            'mode' => array_column(CapacityMode::cases(), 'value'),
            'token' => array_column(CategoryToken::cases(), 'value'),
        ];
    }
}
