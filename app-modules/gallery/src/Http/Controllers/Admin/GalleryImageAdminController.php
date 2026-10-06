<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Gallery\Actions\MoveGalleryImages;
use Konventix\Gallery\Actions\RemoveGalleryImages;
use Konventix\Gallery\Actions\ReorderGalleryImages;
use Konventix\Gallery\Actions\UpdateGalleryImage;
use Konventix\Gallery\Actions\UploadGalleryImage;
use Konventix\Gallery\Data\GalleryImageRowData;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Gallery\Queries\GalleryImagesQuery;
use Konventix\Gallery\Rules\AcceptedGalleryImage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The console's image endpoints for one gallery: the JSON list, upload, the
 * caption/alt form, manual order, removal and the move to another gallery of
 * the brand. Dispatcher-only (ADR-0015, spec Part D): the gallery and image are
 * found through Queries, every write is an Action; a refusal of the module's
 * own (`GalleryRefused`) is answered on the field it belongs to.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GalleryImageAdminController
{
    use ScopesToOperator;

    public function index(string $gallery, ActionDispatcher $dispatcher): JsonResponse
    {
        return response()->json($this->imageRowsOf($dispatcher, $this->findGallery($dispatcher, $gallery)));
    }

    public function store(Request $request, string $gallery, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->findGallery($dispatcher, $gallery);
        $request->validate(['file' => ['required', 'file', 'max:30720', new AcceptedGalleryImage]]);

        /** @var GalleryImage $image */
        $image = $dispatcher->dispatch(UploadGalleryImage::class, $model, $request->file('file'), (string) $request->user()->getAuthIdentifier());

        return response()->json(GalleryImageRowData::ofModel($image->refresh()), 201);
    }

    public function update(Request $request, string $gallery, string $image, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findImage($dispatcher, $this->findGallery($dispatcher, $gallery), $image);
        $data = $request->validate(['caption' => ['nullable', 'string', 'max:300'], 'alt_text' => ['nullable', 'string', 'max:255']]);

        $dispatcher->dispatch(UpdateGalleryImage::class, $model, $data['caption'] ?? null, $data['alt_text'] ?? null);

        return back();
    }

    public function reorder(Request $request, string $gallery, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findGallery($dispatcher, $gallery);
        $ids = $this->ids($request);

        try {
            $dispatcher->dispatch(ReorderGalleryImages::class, $model, $ids);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException();
        }

        return back();
    }

    public function remove(Request $request, string $gallery, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findGallery($dispatcher, $gallery);
        $count = (int) $dispatcher->dispatch(RemoveGalleryImages::class, $model, $this->ids($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{0} No image removed.|{1} :count image removed.|[2,*] :count images removed.', $count)]);

        return back();
    }

    public function move(Request $request, string $gallery, ActionDispatcher $dispatcher): RedirectResponse
    {
        $from = $this->findGallery($dispatcher, $gallery);
        $ids = $this->ids($request);
        $target = (string) $request->validate(['target' => ['required', 'ulid']])['target'];
        $to = $this->findGallery($dispatcher, $target);

        try {
            $count = (int) $dispatcher->dispatch(MoveGalleryImages::class, $from, $to, $ids);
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

    /**
     * An image of another gallery is unknown, whatever its brand.
     */
    private function findImage(ActionDispatcher $dispatcher, Gallery $gallery, string $image): GalleryImage
    {
        /** @var GalleryImage|null $model */
        $model = $dispatcher->query(GalleryImagesQuery::class, app(ConsoleScope::class)->brandIds())
            ->where('gallery_id', $gallery->id)
            ->find($image);

        abort_if($model === null, 404);

        return $model;
    }
}
