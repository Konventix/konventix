<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\CreateStaticPage;
use Konventix\Platform\Actions\DeleteStaticPage;
use Konventix\Platform\Actions\SaveStaticPage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Brands\BrandConsoleReader;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Data\Blocks\BlockTypeOptionData;
use Konventix\Platform\Data\CreateStaticPageData;
use Konventix\Platform\Data\StaticPageData;
use Konventix\Platform\Data\StaticPageRowData;
use Konventix\Platform\Data\UpdateStaticPageData;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Navigation\BrandMenuReader;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\StaticPagesAdminQuery;

/**
 * Operator console: a brand's static pages, composed of registered block
 * types (ROADMAP slice 21a, ADR-0029). Route middleware already requires the
 * admin host, auth and platform.access-admin; the Queries and Actions it
 * dispatches carry the capabilities and the console scope (step-5 R64).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class StaticPageAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, ConsoleSelection $selection, ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['title', 'slug', 'published_at', 'updated_at'], default: 'title');
        $filters = ['brand' => $this->resolveSelectionFilter($request, 'brand', $selection->brandId())];

        $brandNames = $scope->brandNames();

        $pages = $dispatcher->query(
            StaticPagesAdminQuery::class,
            $filters['brand'] === null ? [] : [$filters['brand']],
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
        )
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('admin/pages/Index', [
            'pages' => $pages->through(fn (StaticPage $page): array => (new StaticPageRowData(
                id: $page->getKey(),
                title: $page->title,
                slug: $page->slug,
                brandName: $brandNames[$page->brand_id] ?? '—',
                published: $page->published_at !== null,
                // ISO 8601 with the offset (#243): the table renders it in the
                // reader's own zone and the operator's format.
                updatedAt: $page->updated_at?->toIso8601String(),
            ))->toArray()),
            'brands' => $this->brandOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
        ]);
    }

    public function store(CreateStaticPageData $data, ActionDispatcher $dispatcher, ConsoleSelection $selection, ConsoleScope $scope): RedirectResponse
    {
        $brandId = $data->brandId ?? $selection->brandId();
        $brand = $brandId === null ? null : $scope->brand($brandId);

        if ($brand === null) {
            throw ValidationException::withMessages(['brandId' => __('Pick a brand first.')]);
        }

        $page = $dispatcher->dispatch(CreateStaticPage::class, $brand, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Page created — now add its blocks.')]);

        return to_route('admin.pages.edit', $page->getKey());
    }

    public function edit(string $page, BlockRegistry $registry, MediaLibrary $library, ConsoleEventSources $events, BrandContext $brandContext, BrandUrl $brandUrl, ConsoleScope $scope, ActionDispatcher $dispatcher, BrandConsoleReader $reader, BrandMenuReader $menu): Response
    {
        $model = $dispatcher->query(StaticPagesAdminQuery::class)->whereKey($page)->firstOrFail();
        $brand = $scope->brand($model->brand_id) ?? abort(404);

        return Inertia::render('admin/pages/Edit', [
            'page' => StaticPageData::ofModel(
                $model,
                $brand->name,
                $model->published_at === null ? null : $this->publicUrl($brandUrl->baseFor($brand), $model),
                inMenu: $menu->linksPage($brand->getKey(), $model->getKey()),
            )->toArray(),
            // Editable types are resolved with the page's brand in context:
            // the gate answers per brand, and the admin host has none.
            'types' => $brandContext->withBrand($brand, fn (): array => array_values(array_map(
                fn ($type): array => BlockTypeOptionData::ofType($type)->toArray(),
                $registry->editable(),
            ))),
            'context' => [
                'brandId' => $brand->getKey(),
                'media' => $reader->pickableMedia($brand, $library, libraryOnly: false),
                'events' => $events->hasAny() ? $events->eventsFor($brand->getKey()) : [],
            ],
        ]);
    }

    public function update(string $page, UpdateStaticPageData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $dispatcher->query(StaticPagesAdminQuery::class)->whereKey($page)->firstOrFail();

        $dispatcher->dispatch(SaveStaticPage::class, $model, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Page saved.')]);

        return to_route('admin.pages.edit', $model->getKey());
    }

    public function destroy(string $page, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(DeleteStaticPage::class, $dispatcher->query(StaticPagesAdminQuery::class)->whereKey($page)->firstOrFail());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Page deleted.')]);

        return to_route('admin.pages.index');
    }

    /**
     * The brand's own origin plus this page's path — never the admin host's,
     * which is what `route()` would build here (ADR-0029).
     */
    private function publicUrl(?string $base, StaticPage $page): ?string
    {
        return $base === null ? null : $base.($page->slug === 'home' ? '/' : '/pages/'.$page->slug);
    }
}
