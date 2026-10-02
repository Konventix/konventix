<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\DeleteMediaItem;
use Konventix\Platform\Actions\StoreMediaUpload;
use Konventix\Platform\Data\MediaItemData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;

/**
 * Operator console: the brand-scoped media library (ADR-0035, ADR-0029).
 * Route middleware already requires the admin host, auth and
 * `platform.access-admin`; per-operation capabilities are checked here.
 * Media is brand-owned and the admin host hardens `BrandScope` to nothing,
 * so the index spans brands through the explicit `withoutBrandScope()`
 * escape hatch deliberately.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class MediaAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, MediaLibrary $library): Response
    {
        Gate::authorize(Permission::ViewMedia->value);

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
        $items = MediaItem::withoutBrandScope()
            ->where('access', MediaAccess::Library->value)
            ->when($brand !== null, fn ($query) => $query->forBrand($brand))
            // The count subquery hits brand-scoped MediaUsage — without the
            // explicit escape it reads 0 on the brand-less admin host.
            ->withCount(['usages' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.$request->string('search')->trim().'%';
                $query->where('original_filename', 'ilike', $term);
            })
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('admin/media/Index', [
            'media' => $items->through(fn (MediaItem $item): MediaItemData => MediaItemData::fromModel($item, $library)),
            'brands' => $this->brandOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand]),
        ]);
    }

    public function store(Request $request, StoreMediaUpload $storeMediaUpload): RedirectResponse
    {
        Gate::authorize(Permission::ManageMedia->value);

        $this->upload($request, $storeMediaUpload);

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
    public function quickStore(Request $request, StoreMediaUpload $storeMediaUpload, MediaLibrary $library): JsonResponse
    {
        Gate::authorize(Permission::ManageMedia->value);

        $item = $this->upload($request, $storeMediaUpload);

        return response()->json(MediaItemData::fromModel($item, $library)->toArray(), 201);
    }

    private function upload(Request $request, StoreMediaUpload $storeMediaUpload): MediaItem
    {
        $validated = $request->validate([
            'brand_id' => ['required', 'ulid', new VisibleBrand],
            // No `svg` (#252). The delivery route is unauthenticated and
            // answers from the brand's own origin, so an SVG accepted here is
            // stored XSS against every brand host and the console — and
            // nothing in this application needs one: brand logos, favicons
            // and page images are all raster. `mimes` judges the file's
            // actual type, not the name it arrived under, so renaming an SVG
            // to .png does not get past this line — on a real upload. A
            // file that claims a raster type also has to decode as one:
            // `getimagesize()` reads the header, and refusing here keeps the
            // thumbnail step from being the first to notice (as a 500).
            'file' => [
                'required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,gif,webp,pdf',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value instanceof UploadedFile
                        && str_starts_with((string) $value->getMimeType(), 'image/')
                        && @getimagesize($value->getRealPath()) === false) {
                        $fail(__('The file is not a valid image.'));
                    }
                },
            ],
            'alt_text' => ['nullable', 'string', 'max:255'],
        ]);

        return $storeMediaUpload->handle(
            brandId: $validated['brand_id'],
            file: $validated['file'],
            altText: $validated['alt_text'] ?? null,
            uploadedByUserId: $request->user()?->getKey(),
        );
    }

    public function destroy(string $media, DeleteMediaItem $deleteMediaItem): RedirectResponse
    {
        Gate::authorize(Permission::ManageMedia->value);

        /** @var MediaItem $item */
        $item = MediaItem::withoutBrandScope()->where('access', MediaAccess::Library->value)->findOrFail($media);

        $deleteMediaItem->handle($item);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('File deleted.')]);

        return to_route('admin.media.index');
    }
}
