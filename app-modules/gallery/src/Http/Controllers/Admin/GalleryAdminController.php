<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Gallery\Models\EventSummary;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Gallery\Providers\GalleryServiceProvider;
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
 * Operator console: a brand's galleries (ADR-0077). Brand-bound with an
 * optional event filter that does not default from the selection — a
 * gallery without an event must show too (ruling C3).
 *
 * Runs on the admin host, where `BrandScope` hardens every query to zero
 * rows: every query here escapes it, relation counts included
 * (.ai/rules/app-modules-src.md). Moderation is Platform's page; this
 * module only counts what is open and links there for those who may.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GalleryAdminController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    public function index(Request $request, ConsoleSelection $selection, InteractionsReader $interactions): Response
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $brandIds = $this->operatorBrandIds();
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

        $galleries = Gallery::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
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
        $eventNames = EventSummary::withoutBrandScope()
            ->whereIn('event_id', $page->pluck('event_id')->filter()->unique()->all())
            ->pluck('name', 'event_id');
        $reports = $this->openReportsPerGallery($interactions, array_values($page->map(static fn (Gallery $gallery): string => $gallery->id)->all()));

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
            'canModerate' => Gate::allows(PlatformPermission::ModerateInteractions->value),
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
        ]);
    }

    /**
     * `?brand=` when the list's filter named one, else the console selection
     * when it runs Gallery, else the first such brand.
     */
    public function create(Request $request, ConsoleSelection $selection): Response
    {
        Gate::authorize(Permission::ManageGalleries->value);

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
            ...$this->context($brandId),
            'brands' => array_values(array_filter($this->brandOptions(), fn (array $brand): bool => in_array($brand['id'], $brandIds, true))),
            'openReports' => 0,
        ]);
    }

    public function store(Request $request, CreateGallery $create): RedirectResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $brandId = (string) $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $this->ensureOperatorOwns($brandId);

        $input = GalleryInput::validateAndCreate($request->all());

        try {
            $gallery = $create->handle($brandId, $input);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gallery created.')]);

        return to_route('admin.galleries.edit', $gallery->id);
    }

    public function edit(string $gallery, InteractionsReader $interactions): Response
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $model = $this->findGallery($gallery);

        return Inertia::render('admin/galleries/Edit', [
            'gallery' => GalleryEditData::ofModel($model, GalleryImageAdminController::rowsOf($model))->toArray(),
            ...$this->context($model->brand_id),
            'brands' => [],
            'openReports' => array_sum($this->openReportsPerGallery($interactions, [$model->id])),
        ]);
    }

    public function update(Request $request, string $gallery, UpdateGallery $update): RedirectResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $model = $this->findGallery($gallery);
        $input = GalleryInput::validateAndCreate($request->all());

        try {
            $update->handle($model, $input);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gallery saved.')]);

        return to_route('admin.galleries.edit', $model->id);
    }

    public function destroy(string $gallery, DeleteGallery $delete): RedirectResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $delete->handle($this->findGallery($gallery));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gallery deleted.')]);

        return to_route('admin.galleries.index');
    }

    /**
     * A refusal (no processed image yet) comes back as the `publish` error.
     */
    public function publish(string $gallery, PublishGallery $publish): RedirectResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        try {
            $publish->handle($this->findGallery($gallery));
        } catch (GalleryRefused $refused) {
            return back()->withErrors(['publish' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gallery published.')]);

        return back();
    }

    public function unpublish(string $gallery, UnpublishGallery $unpublish): RedirectResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $unpublish->handle($this->findGallery($gallery));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Gallery unpublished.')]);

        return back();
    }

    /**
     * What the form needs around one brand: its name, its events (this
     * module's own projection, ADR-0004), its other galleries (move
     * targets) and the visibility and comment-mode choices.
     *
     * @return array<string, mixed>
     */
    private function context(string $brandId): array
    {
        return [
            'brand' => ['id' => $brandId, 'name' => app(ConsoleScope::class)->brandNames()[$brandId] ?? '—'],
            'events' => EventSummary::withoutBrandScope()->where('brand_id', $brandId)->orderBy('name')->get()
                ->map(static fn (EventSummary $event): array => ['id' => $event->event_id, 'name' => $event->name ?? $event->event_id])->all(),
            'galleries' => Gallery::withoutBrandScope()->where('brand_id', $brandId)->orderBy('name')->get(['id', 'name'])
                ->map(static fn (Gallery $gallery): array => ['id' => $gallery->id, 'name' => $gallery->name])->all(),
            'commentModes' => array_map(
                static fn (CommentMode $mode): array => ['value' => $mode->value, 'label' => $mode->label()],
                CommentMode::cases(),
            ),
            'canModerate' => Gate::allows(PlatformPermission::ModerateInteractions->value),
        ];
    }

    /**
     * @param  list<string>  $galleryIds
     * @return array<string, int>
     */
    private function openReportsPerGallery(InteractionsReader $interactions, array $galleryIds): array
    {
        if ($galleryIds === []) {
            return [];
        }

        $owner = GalleryImage::withoutBrandScope()->whereIn('gallery_id', $galleryIds)->pluck('gallery_id', 'id')->all();
        $open = $interactions->openReports('gallery', 'image', array_map('strval', array_keys($owner)));
        $perGallery = [];

        foreach ($open as $imageId => $count) {
            $perGallery[$owner[$imageId]] = ($perGallery[$owner[$imageId]] ?? 0) + $count;
        }

        return $perGallery;
    }
}
