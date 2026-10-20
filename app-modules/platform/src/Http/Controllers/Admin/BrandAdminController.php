<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\CreateBrand;
use Konventix\Platform\Actions\UpdateBrand;
use Konventix\Platform\Actions\UpdateBrandFeatures;
use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandConsoleReader;
use Konventix\Platform\Data\BrandData;
use Konventix\Platform\Data\BrandFeatureData;
use Konventix\Platform\Data\UpdateBrandData;
use Konventix\Platform\Features\BrandFeatureRegistry;
use Konventix\Platform\Features\BrandSettingsCardRegistry;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\BrandsQuery;
use Laravel\Pennant\Feature;

/**
 * Operator console: brand management (ADR-0029). Route middleware already
 * requires the admin host, auth and platform.access-admin; per-operation
 * capabilities are checked here.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
class BrandAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, ActionDispatcher $dispatcher): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'slug', 'created_at'], default: 'name');

        // Bounded by the console scope (#163) inside the Query; the table
        // sorts, so the Query's own order is dropped.
        $brands = $dispatcher->query(BrandsQuery::class)
            ->reorder()
            ->with('domains')
            ->withCount('domains')
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.$request->string('search')->trim().'%';

                $query->where(function ($inner) use ($term): void {
                    $inner->where('name', 'ilike', $term)
                        ->orWhere('slug', 'ilike', $term);
                });
            })
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('admin/brands/Index', [
            'brands' => $brands->through(fn (Brand $brand): array => [
                'id' => $brand->getKey(),
                'name' => $brand->name,
                'slug' => $brand->slug,
                'hosts' => $brand->domains->pluck('host')->all(),
            ]),
            'filters' => $this->currentFilters($request, $sort, $perPage),
        ]);
    }

    public function store(BrandData $data, ActionDispatcher $dispatcher, OperatorContext $context): RedirectResponse
    {
        $dispatcher->dispatch(CreateBrand::class, $context->current() ?? abort(404), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Brand created.')]);

        return to_route('admin.brands.index');
    }

    public function edit(Brand $brand, ModuleGate $gate, MediaLibrary $library, BrandFeatureRegistry $features, BrandSettingsCardRegistry $cards, ActionDispatcher $dispatcher, BrandConsoleReader $reader): Response
    {
        $brand = $this->brand($dispatcher, $brand);

        $gateable = collect($gate->gateableModuleNames())->sort()->values();

        return Inertia::render('admin/brands/Edit', [
            'brand' => [
                'id' => $brand->getKey(),
                'name' => $brand->name,
                'slug' => $brand->slug,
                'currency' => $brand->currency,
                'hosts' => $brand->domains()->orderByDesc('is_primary')->pluck('host')->all(),
                'logoMediaId' => $brand->logo_media_id,
                'logoDarkMediaId' => $brand->logo_dark_media_id,
                'faviconMediaId' => $brand->favicon_media_id,
                'locale' => $brand->locale,
            ],
            // What the asset pickers choose from (brand-owned library images).
            'media' => $reader->pickableMedia($brand, $library),
            // Per-brand module activation (ADR-0003): gateable modules with
            // their Pennant state for THIS brand; everything else is always
            // on and only listed so the page tells the whole story.
            'modules' => $gateable
                ->map(fn (string $module): array => [
                    'module' => $module,
                    'active' => Feature::for($brand)->active($gate->featureName($module)),
                ])
                ->all(),
            'alwaysOn' => collect($gate->allModuleNames())
                ->reject(fn (string $module): bool => $gateable->contains($module))
                ->sort()
                ->values()
                ->all(),
            // Per-brand features with no module gate behind them (ADR-0047):
            // Pennant state for THIS brand, same idiom as 'modules' above.
            'features' => collect($features->all())
                ->map(fn ($feature): array => BrandFeatureData::ofFeature(
                    $feature,
                    active: Feature::for($brand)->active($feature->name),
                    brand: $brand,
                )->toArray())
                ->all(),
            // Cards a module adds without a feature behind them; each module
            // decides per viewer whether its card shows (#434).
            'settingsCards' => $cards->for($brand),
        ]);
    }

    public function update(Brand $brand, UpdateBrandData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brand = $this->brand($dispatcher, $brand);

        $dispatcher->dispatch(UpdateBrand::class, $brand, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Brand saved.')]);

        return to_route('admin.brands.edit', $brand);
    }

    public function updateModules(Brand $brand, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brand = $this->brand($dispatcher, $brand);
        // 403 before the body is read (Task 6 ruling).
        $dispatcher->assertAllowed(UpdateBrandModules::class, $brand);

        $data = $request->validate([
            'modules' => ['required', 'array'],
            'modules.*' => ['boolean'],
        ]);

        $dispatcher->dispatch(UpdateBrandModules::class, $brand, array_map(
            fn (mixed $active): bool => (bool) $active,
            $data['modules'],
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Module activation saved.')]);

        return to_route('admin.brands.edit', $brand);
    }

    public function updateFeatures(Brand $brand, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brand = $this->brand($dispatcher, $brand);
        // 403 before the body is read (Task 6 ruling).
        $dispatcher->assertAllowed(UpdateBrandFeatures::class, $brand);

        $data = $request->validate([
            'features' => ['required', 'array'],
            'features.*' => ['boolean'],
        ]);

        $dispatcher->dispatch(UpdateBrandFeatures::class, $brand, array_map(
            fn (mixed $active): bool => (bool) $active,
            $data['features'],
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Feature activation saved.')]);

        return to_route('admin.brands.edit', $brand);
    }

    /**
     * The route-bound brand, re-found through the console scope (#163): any
     * brand at all binds, a sibling of the user's brand or another
     * operator's, so a brand out of reach answers 404, never 403.
     */
    private function brand(ActionDispatcher $dispatcher, Brand $brand): Brand
    {
        return $dispatcher->query(BrandsQuery::class)->whereKey($brand->getKey())->firstOrFail();
    }
}
