<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Actions\DeleteSponsor;
use Konventix\Sponsoring\Actions\UpdateSponsor;
use Konventix\Sponsoring\Data\SponsorEditData;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Data\SponsorRowData;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Providers\SponsoringServiceProvider;
use Konventix\Sponsoring\Support\SponsorReferences;

/**
 * Operator console: a brand's sponsors (event sponsors design §4
 * "Sponsors"). The list spans the brands in scope that run Sponsoring, with
 * the usual brand filter defaulting to the console selection; the form works
 * on one brand, whose media library feeds both logo pickers.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class SponsorAdminController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    public function index(Request $request, ConsoleSelection $selection, MediaLibrary $library, SponsorReferences $references): Response
    {
        Gate::authorize(Permission::ManageSponsors->value);

        $brandIds = $this->operatorBrandIds();
        throw_if($brandIds === [], new ModuleInactiveInConsole(SponsoringServiceProvider::moduleName()));

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'created_at'], default: 'name');
        $filters = [
            'brand' => $this->resolveSelectionFilter($request, 'brand', $selection->brandId()),
            'status' => $this->resolveFilters($request, ['status' => ['active', 'inactive']])['status'],
        ];

        $brandNames = array_intersect_key(app(ConsoleScope::class)->brandNames(), array_flip($brandIds));

        $sponsors = Sponsor::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->when($request->filled('search'), function ($query) use ($request): void {
                $query->where('name', 'ilike', '%'.addcslashes((string) $request->string('search')->trim(), '\\%_').'%');
            })
            ->when($filters['brand'] !== null, fn ($query) => $query->forBrand((string) $filters['brand']))
            ->when($filters['status'] !== null, fn ($query) => $query->where('active', $filters['status'] === 'active'))
            ->orderBy($sort['column'], $sort['direction'])
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        $eventCounts = $references->eventCounts(array_values(array_map(static fn (Sponsor $sponsor): string => (string) $sponsor->getKey(), $sponsors->items())));

        return Inertia::render('admin/sponsors/Index', [
            'sponsors' => $sponsors->through(fn (Sponsor $sponsor): array => SponsorRowData::ofModel(
                $sponsor,
                $brandNames[$sponsor->brand_id] ?? '—',
                $eventCounts[(string) $sponsor->getKey()] ?? 0,
                $library,
            )->toArray()),
            'brands' => $this->operatorBrandOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
        ]);
    }

    /**
     * The form for a new sponsor of one brand: `?brand=` when the list's
     * filter named one, else the console selection when it runs Sponsoring,
     * else the first such brand. Switching the brand reloads this page, so
     * the picker always offers the chosen brand's own images.
     */
    public function create(Request $request, ConsoleSelection $selection, MediaLibrary $library): Response
    {
        Gate::authorize(Permission::ManageSponsors->value);

        $brandIds = $this->operatorBrandIds();
        throw_if($brandIds === [], new ModuleInactiveInConsole(SponsoringServiceProvider::moduleName()));

        $requested = $request->query('brand');
        $brandId = match (true) {
            is_string($requested) && $requested !== '' => $requested,
            in_array($selection->brandId(), $brandIds, true) => (string) $selection->brandId(),
            default => $brandIds[0],
        };

        $this->ensureOperatorOwns($brandId);

        return Inertia::render('admin/sponsors/Edit', [
            'sponsor' => null,
            'brand' => ['id' => $brandId, 'name' => app(ConsoleScope::class)->brandNames()[$brandId] ?? '—'],
            'brands' => $this->operatorBrandOptions(),
            'media' => $library->pickableImages($brandId),
        ]);
    }

    public function store(Request $request, CreateSponsor $createSponsor): RedirectResponse
    {
        Gate::authorize(Permission::ManageSponsors->value);

        $brandId = (string) $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $this->ensureOperatorOwns($brandId);

        $sponsor = $createSponsor->handle($brandId, SponsorInput::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sponsor created.')]);

        return to_route('admin.sponsors.edit', $sponsor->getKey());
    }

    public function edit(string $sponsor, MediaLibrary $library, SponsorReferences $references): Response
    {
        Gate::authorize(Permission::ManageSponsors->value);

        $model = $this->findSponsor($sponsor);

        return Inertia::render('admin/sponsors/Edit', [
            'sponsor' => SponsorEditData::ofModel($model, $references->eventCount($model), $references->pageCount($model))->toArray(),
            'brand' => ['id' => $model->brand_id, 'name' => app(ConsoleScope::class)->brandNames()[$model->brand_id] ?? '—'],
            'brands' => [],
            'media' => $library->pickableImages($model->brand_id),
        ]);
    }

    public function update(Request $request, string $sponsor, UpdateSponsor $updateSponsor): RedirectResponse
    {
        Gate::authorize(Permission::ManageSponsors->value);

        $model = $this->findSponsor($sponsor);

        $updateSponsor->handle($model, SponsorInput::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sponsor saved.')]);

        return to_route('admin.sponsors.edit', $model->getKey());
    }

    /**
     * A refusal (D-SPO-05) comes back as the `sponsor` form error on the
     * page the request came from; the page says to deactivate instead.
     */
    public function destroy(string $sponsor, DeleteSponsor $deleteSponsor): RedirectResponse
    {
        Gate::authorize(Permission::ManageSponsors->value);

        $deleteSponsor->handle($this->findSponsor($sponsor));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sponsor deleted.')]);

        return to_route('admin.sponsors.index');
    }
}
