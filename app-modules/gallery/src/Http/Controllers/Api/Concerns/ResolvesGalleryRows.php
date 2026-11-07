<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Gallery\Providers\GalleryServiceProvider;
use Konventix\Gallery\Queries\GalleriesQuery;
use Konventix\Gallery\Queries\GalleryImagesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * What the token API's Gallery controllers share, and only lookups: the brand
 * of the path (`ResolveApiBrand`, inside the token's scope), the module gate,
 * and the gallery and image below it through the same Queries as the console.
 *
 * A gallery or image of another brand, or an image of another gallery, is a
 * 404, never a 403 (no existence leak); a brand with Gallery off is a 403 (the
 * write Actions refuse it alike). The capability checks are the Queries' and
 * the Actions', never this trait's (ADR-0073).
 */
trait ResolvesGalleryRows
{
    private function brandId(Request $request): string
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // `/v1` routes are not Pennant-gated: every endpoint asks (ADR-0003).
        abort_unless(app(ModuleGate::class)->isActiveForBrand(GalleryServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return (string) $brand->getKey();
    }

    private function gallery(ActionDispatcher $dispatcher, string $brandId, string $gallery): Gallery
    {
        /** @var Gallery|null $model */
        $model = $dispatcher->query(GalleriesQuery::class, [$brandId])->find($gallery);

        abort_if($model === null, 404);

        return $model;
    }

    private function image(ActionDispatcher $dispatcher, Gallery $gallery, string $image): GalleryImage
    {
        /** @var GalleryImage|null $model */
        $model = $dispatcher->query(GalleryImagesQuery::class, [$gallery->brand_id])
            ->where('gallery_id', $gallery->id)
            ->find($image);

        abort_if($model === null, 404);

        return $model;
    }
}
