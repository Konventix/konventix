<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Gallery\Access\GalleryPresenter;
use Konventix\Gallery\Access\VisibleGalleries;
use Konventix\Gallery\Data\GalleryHeaderData;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;

/**
 * The public gallery pages (spec §6). Everything a viewer may not see is a
 * 404 (D-GAL-02) — a draft, a restricted gallery, another brand's, a
 * pending image. `/gallery/{slug}/{image}` is the same page with the panel
 * open, server-rendered so the link works without JavaScript.
 */
final class GalleryController
{
    public function index(Request $request, VisibleGalleries $visible, GalleryPresenter $presenter): Response
    {
        $galleries = $visible->query($this->viewerId($request))
            ->withCount(['images as ready_count' => fn ($query) => $query->where('processing_state', ImageProcessingState::Ready)])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->simplePaginate(24);

        return Inertia::render('gallery/Index', [
            'galleries' => $presenter->tiles(collect($galleries->items())),
            'nextPageUrl' => $galleries->nextPageUrl(),
        ]);
    }

    public function show(Request $request, string $slug, VisibleGalleries $visible, GalleryPresenter $presenter, ?string $image = null): Response
    {
        $gallery = $visible->bySlug($slug, $this->viewerId($request));
        abort_if($gallery === null, 404);

        $expanded = null;

        if ($image !== null) {
            $expanded = GalleryImage::query()->where('gallery_id', $gallery->id)->where('processing_state', ImageProcessingState::Ready)->find($image);
            abort_if($expanded === null, 404);
        }

        return Inertia::render('gallery/Show', [
            'gallery' => GalleryHeaderData::ofModel($gallery),
            'images' => $presenter->firstPageIncluding($gallery, $expanded),
            'expanded' => $expanded === null ? null : $presenter->expanded($gallery, $expanded, $request->user()),
            'openGraph' => $presenter->openGraph($gallery, $expanded),
        ]);
    }

    public function images(Request $request, string $slug, VisibleGalleries $visible, GalleryPresenter $presenter): JsonResponse
    {
        $gallery = $visible->bySlug($slug, $this->viewerId($request));
        abort_if($gallery === null, 404);

        $cursor = $request->query('cursor');

        return response()->json($presenter->page($gallery, is_string($cursor) ? $cursor : null));
    }

    private function viewerId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return $id === null ? null : (string) $id;
    }
}
