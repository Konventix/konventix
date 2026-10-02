<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers;

use Illuminate\Http\Request;
use Konventix\Gallery\Access\GalleryAccess;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Media\GalleryVariants;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Media\ProtectedMedia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `GET /gallery/media/{image}/{variant}` (D-GAL-06): the only door to a
 * restricted gallery's images. Visibility is checked on every request and
 * the answer is private to the browser for five minutes; everything a
 * viewer may not see is a 404 (D-GAL-02). The original is never served
 * here — organisers fetch it from the console.
 */
final class GalleryMediaController
{
    public function __invoke(Request $request, string $image, string $variant, GalleryAccess $access, ProtectedMedia $media): StreamedResponse
    {
        $model = GalleryImage::query()->with('gallery')->find($image);

        abort_if($model === null || $model->gallery === null || $model->processing_state !== ImageProcessingState::Ready, 404);

        $viewer = $request->user()?->getAuthIdentifier();

        abort_unless($access->canView($model->gallery, $viewer === null ? null : (string) $viewer), 404);

        return $media->respond($model->media_item_id, $variant, GalleryVariants::CACHE);
    }
}
