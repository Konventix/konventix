<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers;

use Illuminate\Http\Request;
use Konventix\Gallery\Http\Controllers\Concerns\ReadsAsViewer;
use Konventix\Gallery\Media\GalleryVariants;
use Konventix\Gallery\Queries\ViewableImagesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Media\ProtectedMedia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The protected-media read (ADR-0077, spec D3): an image of a gallery that is
 * not served publicly, delivered privately to whoever may see the gallery. The
 * audience rule is `ViewableImagesQuery`'s; an image the reader may not see —
 * or that does not exist, is another brand's, still processing, or belongs to
 * a module that is off (the route's own gate) — is simply absent, hence 404:
 * a refusal must not tell the two apart (D-GAL-02).
 */
final class GalleryMediaController
{
    use ReadsAsViewer;

    public function __invoke(Request $request, string $image, string $variant, ActionDispatcher $dispatcher, ProtectedMedia $media): StreamedResponse
    {
        $model = $this->reader($request, $dispatcher)->query(ViewableImagesQuery::class)->find($image);

        abort_if($model === null, 404);

        return $media->respond($model->media_item_id, $variant, GalleryVariants::CACHE);
    }
}
