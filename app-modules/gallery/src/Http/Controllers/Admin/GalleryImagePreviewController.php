<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin;

use Illuminate\Support\Facades\Gate;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Media\GalleryVariants;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Enums\Permission as PlatformPermission;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `GET /admin/galleries/images/{image}/{variant}`: the console's view of a
 * gallery image in any state (drafts included) and the only place the
 * original is served, as a download that is never cached. Gallery editors
 * and moderators may fetch the variants; the original (camera data, GPS
 * included) is for gallery editors only — a moderator judges the `large`
 * variant (D-GAL-05). An image of a brand the console cannot reach or whose
 * brand has Gallery off is a 404.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GalleryImagePreviewController
{
    public function __invoke(string $image, string $variant, ConsoleScope $scope, ModuleGate $gate, ProtectedMedia $media): StreamedResponse
    {
        abort_unless(Gate::any([Permission::ManageGalleries->value, PlatformPermission::ModerateInteractions->value]), 403);

        $model = GalleryImage::withoutBrandScope()->find($image);

        abort_if($model === null || ! $scope->allows($model->brand_id) || ! $gate->isActiveForBrand('gallery', $model->brand_id), 404);

        if ($variant === 'original') {
            abort_unless(Gate::allows(Permission::ManageGalleries->value), 403);

            return $media->respond($model->media_item_id, null, 'private, no-store', $model->original_filename ?? 'image-'.$model->id);
        }

        return $media->respond($model->media_item_id, $variant, GalleryVariants::CACHE);
    }
}
