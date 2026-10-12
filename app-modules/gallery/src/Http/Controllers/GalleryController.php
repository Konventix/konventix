<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Gallery\Access\GalleryPresenter;
use Konventix\Gallery\Data\GalleryHeaderData;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Http\Controllers\Concerns\ReadsAsViewer;
use Konventix\Gallery\Queries\ViewableGalleriesQuery;
use Konventix\Gallery\Queries\ViewableImagesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Caching\GuestPageCache;

/**
 * The public gallery pages (spec §6). Everything a viewer may not see is a
 * 404 (D-GAL-02) — a draft, a restricted gallery, another brand's, a
 * pending image. `/gallery/{slug}/{image}` is the same page with the panel
 * open, server-rendered so the link works without JavaScript.
 *
 * Since ADR-0015 the audience rule is not repeated here: every read goes
 * through `ViewableGalleriesQuery` / `ViewableImagesQuery` as the viewer's
 * actor, and "no row" is what the 404 answers.
 */
final class GalleryController
{
    use ReadsAsViewer;

    public function index(Request $request, ActionDispatcher $dispatcher, GalleryPresenter $presenter): Response
    {
        $galleries = $this->reader($request, $dispatcher)->query(ViewableGalleriesQuery::class)
            ->withCount(['images as ready_count' => fn ($query) => $query->where('processing_state', ImageProcessingState::Ready)])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->simplePaginate(24);

        GuestPageCache::doNotCachePastTheLastPage($request, $galleries);

        return Inertia::render('gallery/Index', [
            'galleries' => $presenter->tiles(collect($galleries->items())),
            'nextPageUrl' => $galleries->nextPageUrl(),
        ]);
    }

    public function show(Request $request, string $slug, ActionDispatcher $dispatcher, GalleryPresenter $presenter, ?string $image = null): Response
    {
        $reader = $this->reader($request, $dispatcher);

        $gallery = $reader->query(ViewableGalleriesQuery::class)->where('slug', $slug)->first();
        abort_if($gallery === null, 404);

        $expanded = null;

        if ($image !== null) {
            $expanded = $reader->query(ViewableImagesQuery::class)->where('gallery_id', $gallery->id)->find($image);
            abort_if($expanded === null, 404);
        }

        return Inertia::render('gallery/Show', [
            'gallery' => GalleryHeaderData::ofModel($gallery),
            'images' => $presenter->firstPageIncluding($gallery, $expanded),
            'expanded' => $expanded === null ? null : $presenter->expanded($gallery, $expanded, $request->user()),
            'openGraph' => $presenter->openGraph($gallery, $expanded),
        ]);
    }

    public function images(Request $request, string $slug, ActionDispatcher $dispatcher, GalleryPresenter $presenter): JsonResponse
    {
        $gallery = $this->reader($request, $dispatcher)->query(ViewableGalleriesQuery::class)->where('slug', $slug)->first();
        abort_if($gallery === null, 404);

        $cursor = $request->query('cursor');

        return response()->json($presenter->page($gallery, is_string($cursor) ? $cursor : null));
    }
}
