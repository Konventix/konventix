<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin;

use Konventix\Gallery\Media\GalleryVariants;
use Konventix\Gallery\Queries\GalleryImagesQuery;
use Konventix\Gallery\Queries\ModeratedGalleryImagesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The console's private preview of an image (any processing state, drafts
 * included): for gallery managers and for moderators, who must see what a
 * report is about. Never cached in a shared cache. The original — with its
 * camera data — is for managers only; a moderator gets the rendered variants.
 * Two Queries, one builder: managers first, then moderators; a person holding
 * neither gets the dispatcher's refusal (403). A brand out of scope or with
 * Gallery off is a 404.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GalleryImagePreviewController
{
    public function __invoke(string $image, string $variant, ActionDispatcher $dispatcher, ConsoleScope $scope, ModuleGate $gate, ProtectedMedia $media): StreamedResponse
    {
        $manages = true;

        try {
            $images = $dispatcher->query(GalleryImagesQuery::class, $scope->brandIds());
        } catch (AuthorizationDenied) {
            $manages = false;
            $images = $dispatcher->query(ModeratedGalleryImagesQuery::class, $scope->brandIds());
        }

        $model = $images->find($image);

        abort_if($model === null || ! $gate->isActiveForBrand('gallery', $model->brand_id), 404);

        if ($variant === 'original') {
            abort_unless($manages, 403);

            return $media->respond($model->media_item_id, null, 'private, no-store', $model->original_filename ?? 'image-'.$model->id);
        }

        return $media->respond($model->media_item_id, $variant, GalleryVariants::CACHE);
    }
}
