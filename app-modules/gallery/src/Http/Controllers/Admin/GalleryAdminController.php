<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Gallery\Actions\CreateGallery;
use Konventix\Gallery\Actions\DeleteGallery;
use Konventix\Gallery\Actions\PublishGallery;
use Konventix\Gallery\Actions\UnpublishGallery;
use Konventix\Gallery\Actions\UpdateGallery;
use Konventix\Gallery\Data\GalleryEditData;
use Konventix\Gallery\Data\GalleryInput;
use Konventix\Gallery\Data\GalleryRowData;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Gallery\Models\EventSummary;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Providers\GalleryServiceProvider;
use Konventix\Gallery\Queries\EventSummariesQuery;
use Konventix\Gallery\Queries\GalleriesQuery;
use Konventix\Gallery\Queries\GalleryImagesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\Permission as PlatformPermission;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Interactions\InteractionsReader;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;

/**
 * Operator console: the galleries of the brands in scope (spec §Console).
 * Dispatcher-only (ADR-0015, spec Part D): reads go through `GalleriesQuery`
 * and its siblings, writes through the gallery Actions; nothing here checks a
 * gate or names a model. A brand with Gallery off is the console's "module not
 * enabled" page, a brand out of scope a plain 404 (#420, #163).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GalleryAdminController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleSelection $selection, InteractionsReader $interactions): Response
    {
        $brandIds = $this->operatorBrandIds();
        // The Query first: it is the capability check, so a person without it
        // is told 403 before the module's "not enabled" 404.
        $rows = $dispatcher->query(GalleriesQuery::class, $brandIds);
        throw_if($brandIds === [], new ModuleInactiveInConsole(GalleryServiceProvider::moduleName()));

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'published_at', 'created_at'], default: 'name');
        $filters = [
            'brand' => $this->resolveBrandFilter($request),
            'event' => $this->resolveFilters($request, ['event' => null])['event'],
            ...$this->resolveFilters($request, [
                'state' => array_map(static fn (GalleryState $state): string => $state->value, GalleryState::cases()),
                'visibility' => array_map(static fn (GalleryVisibility $visibility): string => $visibility->value, GalleryVisibility::cases()),
            ]),
        ];

        $galleries = $rows
            ->withCount(['images' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->when($request->filled('search'), function ($query) use ($request): void {
                $query->where('name', 'ilike', '%'.addcslashes((string) $request->string('search')->trim(), '\\%_').'%');
            })
            ->when($filters['brand'] !== null, fn ($query) => $query->forBrand((string) $filters['brand']))
            ->when($filters['event'] !== null, fn ($query) => $query->where('event_id', $filters['event']))
            ->when($filters['state'] !== null, fn ($query) => $query->where('state', $filters['state']))
            ->when($filters['visibility'] !== null, fn ($query) => $query->where('visibility', $filters['visibility']))
            ->orderBy($sort['column'], $sort['direction'])
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        $page = $galleries->getCollection();
        $brandNames = app(ConsoleScope::class)->brandNames();
        $eventNames = $dispatcher->query(EventSummariesQuery::class, $brandIds)
            ->whereIn('event_id', $page->pluck('event_id')->filter()->unique()->all())
            ->pluck('name', 'event_id');
        $reports = $this->openReportsPerGallery($dispatcher, $interactions, array_values($page->map(static fn (Gallery $gallery): string => $gallery->id)->all()));

        return Inertia::render('admin/galleries/Index', [
            'galleries' => $galleries->through(fn (Gallery $gallery): array => (new GalleryRowData(
                id: $gallery->id,
                name: $gallery->name,
                brandName: $brandNames[$gallery->brand_id] ?? '—',
                eventName: $gallery->event_id === null ? null : ($eventNames[$gallery->event_id] ?? $gallery->event_id),
                visibility: $gallery->visibility,
                state: $gallery->state,
                imageCount: (int) $gallery->getAttribute('images_count'),
                openReports: $reports[$gallery->id] ?? 0,
                moving: $gallery->isMoving(),
            ))->toArray()),
            'brands' => array_values(array_filter($this->brandOptions(), fn (array $brand): bool => in_array($brand['id'], $brandIds, true))),
            'events' => array_map(
                static fn (array $event): array => ['id' => $event['id'], 'name' => $event['name']],
                app(ConsoleEventSources::class)->eventsFor($filters['brand']),
            ),
            'canModerate' => $this->holds($request, PlatformPermission::ModerateInteractions),
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
        ]);
    }

    public function create(Request $request, ActionDispatcher $dispatcher, ConsoleSelection $selection): Response
    {
        $this->requireManageGalleries($dispatcher);

        $brandIds = $this->operatorBrandIds();
        throw_if($brandIds === [], new ModuleInactiveInConsole(GalleryServiceProvider::moduleName()));

        $requested = $request->query('brand');
        $brandId = match (true) {
            is_string($requested) && $requested !== '' => $requested,
            in_array($selection->brandId(), $brandIds, true) => (string) $selection->brandId(),
            default => $brandIds[0],
        };

        $this->ensureOperatorOwns($brandId);

        return Inertia::render('admin/galleries/Edit', [
            'gallery' => null,
            ...$this->context($request, $dispatcher, $brandId),
            'brands' => array_values(array_filter($this->brandOptions(), fn (array $brand): bool => in_array($brand['id'], $brandIds, true))),
            'openReports' => 0,
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->requireManageGalleries($dispatcher);

        $brandId = (string) $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $this->ensureOperatorOwns($brandId);

        $input = GalleryInput::validateAndCreate($request->all());

        try {
            /** @var Gallery $gallery */
            $gallery = $dispatcher->dispatch(CreateGallery::class, $brandId, $input);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gallery created.')]);

        return to_route('admin.galleries.edit', $gallery->id);
    }

    public function edit(Request $request, string $gallery, ActionDispatcher $dispatcher, InteractionsReader $interactions): Response
    {
        $model = $this->findGallery($dispatcher, $gallery);

        return Inertia::render('admin/galleries/Edit', [
            'gallery' => GalleryEditData::ofModel($model, $this->imageRowsOf($dispatcher, $model))->toArray(),
            ...$this->context($request, $dispatcher, $model->brand_id),
            'brands' => [],
            'openReports' => array_sum($this->openReportsPerGallery($dispatcher, $interactions, [$model->id])),
        ]);
    }

    public function update(Request $request, string $gallery, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findGallery($dispatcher, $gallery);
        $input = GalleryInput::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(UpdateGallery::class, $model, $input);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gallery saved.')]);

        return to_route('admin.galleries.edit', $model->id);
    }

    public function destroy(string $gallery, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(DeleteGallery::class, $this->findGallery($dispatcher, $gallery));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gallery deleted.')]);

        return to_route('admin.galleries.index');
    }

    public function publish(string $gallery, ActionDispatcher $dispatcher): RedirectResponse
    {
        try {
            $dispatcher->dispatch(PublishGallery::class, $this->findGallery($dispatcher, $gallery));
        } catch (GalleryRefused $refused) {
            return back()->withErrors(['publish' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gallery published.')]);

        return back();
    }

    public function unpublish(string $gallery, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(UnpublishGallery::class, $this->findGallery($dispatcher, $gallery));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gallery unpublished.')]);

        return back();
    }

    /**
     * What the editor needs beside the gallery: the brand, its events (for the
     * "event" visibility), its other galleries (the move target) and the
     * comment modes, plus whether the person may moderate.
     *
     * @return array<string, mixed>
     */
    private function context(Request $request, ActionDispatcher $dispatcher, string $brandId): array
    {
        $brandIds = app(ConsoleScope::class)->brandIds();

        return [
            'brand' => ['id' => $brandId, 'name' => app(ConsoleScope::class)->brandNames()[$brandId] ?? '—'],
            'events' => $dispatcher->query(EventSummariesQuery::class, $brandIds)->where('brand_id', $brandId)->orderBy('name')->get()
                ->map(static fn (EventSummary $event): array => ['id' => $event->event_id, 'name' => $event->name ?? $event->event_id])->all(),
            'galleries' => $dispatcher->query(GalleriesQuery::class, $brandIds)->where('brand_id', $brandId)->orderBy('name')->get(['id', 'name'])
                ->map(static fn (Gallery $gallery): array => ['id' => $gallery->id, 'name' => $gallery->name])->all(),
            'commentModes' => array_map(
                static fn (CommentMode $mode): array => ['value' => $mode->value, 'label' => $mode->label()],
                CommentMode::cases(),
            ),
            'canModerate' => $this->holds($request, PlatformPermission::ModerateInteractions),
        ];
    }

    /**
     * Open reports per gallery, summed over its images (a report is on an
     * image; the list shows galleries).
     *
     * @param  list<string>  $galleryIds
     * @return array<string, int>
     */
    private function openReportsPerGallery(ActionDispatcher $dispatcher, InteractionsReader $interactions, array $galleryIds): array
    {
        if ($galleryIds === []) {
            return [];
        }

        $owner = $dispatcher->query(GalleryImagesQuery::class, app(ConsoleScope::class)->brandIds())
            ->whereIn('gallery_id', $galleryIds)
            ->pluck('gallery_id', 'id')
            ->all();
        $open = $interactions->openReports('gallery', 'image', array_map('strval', array_keys($owner)));
        $perGallery = [];

        foreach ($open as $imageId => $count) {
            $perGallery[$owner[$imageId]] = ($perGallery[$owner[$imageId]] ?? 0) + $count;
        }

        return $perGallery;
    }
}
