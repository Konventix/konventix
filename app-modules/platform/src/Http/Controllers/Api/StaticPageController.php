<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\CreateStaticPage;
use Konventix\Platform\Actions\SaveStaticPage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\CreateStaticPageData;
use Konventix\Platform\Data\UpdateStaticPageData;
use Konventix\Platform\Models\StaticPage;

/**
 * Upserts a brand's page by its slug; the slug is the route's.
 */
final class StaticPageController
{
    public function __invoke(Request $request, string $slug, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $request->merge(['slug' => $slug]);
        $data = UpdateStaticPageData::from($request);

        $page = StaticPage::withoutBrandScope()->where('brand_id', $brand->getKey())->where('slug', $slug)->first()
            ?? $dispatcher->dispatch(CreateStaticPage::class, $brand, CreateStaticPageData::from(['title' => $data->title, 'slug' => $slug]));

        $page = $dispatcher->dispatch(SaveStaticPage::class, $page, $data);

        return response()->json(['data' => [
            'id' => $page->getKey(),
            'slug' => $page->slug,
            'title' => $page->title,
            'published' => $page->published_at !== null,
            'visibility' => $page->visibility->value,
            'blocks' => $page->blocks?->toArray() ?? [],
        ]]);
    }
}
