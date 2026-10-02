<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Konventix\Gallery\Actions\UploadGalleryImage;
use Konventix\Gallery\Data\GalleryImageRowData;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Gallery\Rules\AcceptedGalleryImage;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The console's image endpoints. `store()` takes one file per request (the
 * page sends a bulk upload as several) and answers the pending row.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GalleryImageAdminController
{
    use ScopesToOperator;

    public function store(Request $request, string $gallery, UploadGalleryImage $upload): JsonResponse
    {
        Gate::authorize(Permission::ManageGalleries->value);

        $model = $this->findGallery($gallery);
        $request->validate(['file' => ['required', 'file', 'max:30720', new AcceptedGalleryImage]]);

        $image = $upload->handle($model, $request->file('file'), (string) $request->user()->getAuthIdentifier());

        return response()->json(GalleryImageRowData::ofModel($image->refresh(), $image->original_filename ?? ''), 201);
    }
}
