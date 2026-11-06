<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\DeleteMediaItem;
use Konventix\Platform\Actions\UploadMediaItem;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\MediaItemData;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\MediaUploadRules;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\MediaItemsQuery;
use Konventix\Platform\Rules\VisibleBrand;

/**
 * Operator console: the brand-scoped media library (ADR-0035, ADR-0029).
 * Route middleware already requires the admin host, auth and
 * `platform.access-admin`; the Queries and Actions it dispatches carry the
 * per-operation capabilities and the console scope (step-5 R64).
 * Media is brand-owned and the admin host hardens `BrandScope` to nothing,
 * so the index spans brands through the explicit `withoutBrandScope()`
 * escape hatch deliberately.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class MediaAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, MediaLibrary $library, ActionDispatcher $dispatcher): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort(
            $request,
            allowedSorts: ['original_filename', 'size_bytes', 'created_at'],
            default: 'created_at',
        );

        if (! $request->filled('sort')) {
            $sort['direction'] = 'desc';
        }

        // D-SEL-01: the brand filter defaults from the console selection.
        $brand = $this->resolveBrandFilter($request);

        // Gallery media is managed by its gallery, not here (ADR-0077).
        $items = $dispatcher->query(
            MediaItemsQuery::class,
            $brand === null ? [] : [$brand],
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
        )
            // The count subquery hits brand-scoped MediaUsage — without the
            // explicit escape it reads 0 on the brand-less admin host.
            ->withCount(['usages' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('admin/media/Index', [
            'media' => $items->through(fn (MediaItem $item): MediaItemData => MediaItemData::fromModel($item, $library)),
            'brands' => $this->brandOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand]),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->upload($request, $dispatcher);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('File uploaded.')]);

        return to_route('admin.media.index');
    }

    /**
     * The same upload, answered as JSON (#292): the media picker inside a
     * brand, product, block or event form calls this so an operator can add
     * a picture without leaving the form for the library. One Action behind
     * two doors — the validation and the capability are those of `store()`,
     * only the answer differs, because the picker wants the item back to
     * select it, not a redirect to the index.
     */
    public function quickStore(Request $request, MediaLibrary $library, ActionDispatcher $dispatcher): JsonResponse
    {
        $item = $this->upload($request, $dispatcher);

        return response()->json(MediaItemData::fromModel($item, $library)->toArray(), 201);
    }

    private function upload(Request $request, ActionDispatcher $dispatcher): MediaItem
    {
        $validated = $request->validate([
            'brand_id' => ['required', 'ulid', new VisibleBrand],
            // One rule set with the token API (`Media\MediaUploadRules`): no SVG (#252), a real image.
            'file' => MediaUploadRules::file(),
            'alt_text' => MediaUploadRules::altText(),
        ]);

        // Validation runs before the capability (addendum §7 #3).
        return $dispatcher->dispatch(
            UploadMediaItem::class,
            $validated['brand_id'],
            $validated['file'],
            $validated['alt_text'] ?? null,
            $request->user()?->getKey(),
        );
    }

    public function destroy(string $media, ActionDispatcher $dispatcher): RedirectResponse
    {
        $item = $dispatcher->query(MediaItemsQuery::class)->findOrFail($media);

        $dispatcher->dispatch(DeleteMediaItem::class, $item);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('File deleted.')]);

        return to_route('admin.media.index');
    }
}
