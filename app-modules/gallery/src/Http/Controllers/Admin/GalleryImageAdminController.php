<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Konventix\Gallery\Actions\MoveGalleryImages;
use Konventix\Gallery\Actions\RemoveGalleryImages;
use Konventix\Gallery\Actions\ReorderGalleryImages;
use Konventix\Gallery\Actions\UpdateGalleryImage;
use Konventix\Gallery\Actions\UploadGalleryImage;
use Konventix\Gallery\Data\GalleryImageRowData;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Gallery\Rules\AcceptedGalleryImage;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The console's image endpoints. `store()` takes one file per request (the
 * page sends a bulk upload as several) and answers the pending row;
 * `index()` is the page's poll while images are still processing.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GalleryImageAdminController
{
    use ScopesToOperator;

    /**
     * Every image of the gallery in grid order, any processing state.
     *
     * @return list<GalleryImageRowData>
     */
    public static function rowsOf(Gallery $gallery): array
    {
        return array_values(GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->orderBy('sort_key')->orderBy('id')->get()
            ->map(static fn (GalleryImage $image): GalleryImageRowData => GalleryImageRowData::ofModel($image))
            ->all());
    }

    public function index(string $gallery): JsonResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        return response()->json(self::rowsOf($this->findGallery($gallery)));
    }

    public function store(Request $request, string $gallery, UploadGalleryImage $upload): JsonResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $model = $this->findGallery($gallery);
        $request->validate(['file' => ['required', 'file', 'max:30720', new AcceptedGalleryImage]]);

        $image = $upload->handle($model, $request->file('file'), (string) $request->user()->getAuthIdentifier());

        return response()->json(GalleryImageRowData::ofModel($image->refresh()), 201);
    }

    public function update(Request $request, string $gallery, string $image, UpdateGalleryImage $update): RedirectResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $model = $this->findImage($this->findGallery($gallery), $image);
        $data = $request->validate(['caption' => ['nullable', 'string', 'max:300'], 'alt_text' => ['nullable', 'string', 'max:255']]);

        $update->handle($model, $data['caption'] ?? null, $data['alt_text'] ?? null);

        return back();
    }

    public function reorder(Request $request, string $gallery, ReorderGalleryImages $reorder): RedirectResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $model = $this->findGallery($gallery);
        $ids = $this->ids($request);

        try {
            $reorder->handle($model, $ids);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException();
        }

        return back();
    }

    public function remove(Request $request, string $gallery, RemoveGalleryImages $remove): RedirectResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $model = $this->findGallery($gallery);
        $count = $remove->handle($model, $this->ids($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{0} No image removed.|{1} :count image removed.|[2,*] :count images removed.', $count)]);

        return back();
    }

    public function move(Request $request, string $gallery, MoveGalleryImages $move): RedirectResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $from = $this->findGallery($gallery);
        $ids = $this->ids($request);
        $target = (string) $request->validate(['target' => ['required', 'ulid']])['target'];
        $to = $this->findGallery($target);

        try {
            $count = $move->handle($from, $to, $ids);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{0} No image moved.|{1} :count image moved to :gallery.|[2,*] :count images moved to :gallery.', $count, ['gallery' => $to->name])]);

        return back();
    }

    /**
     * @return list<string>
     */
    private function ids(Request $request): array
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['required', 'ulid', 'distinct']])['ids'];

        return array_values(array_map('strval', $ids));
    }

    private function findImage(Gallery $gallery, string $image): GalleryImage
    {
        $model = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->find($image);

        abort_if($model === null, 404);

        return $model;
    }
}
