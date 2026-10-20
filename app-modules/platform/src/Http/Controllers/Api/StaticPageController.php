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
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Queries\EditableStaticPagesQuery;

/**
 * Upserts a brand's page by its slug; the slug is the route's.
 */
final class StaticPageController
{
    #[Endpoint(summary: 'Create or replace a static page by slug', errors: ['validation_failed'], request: UpdateStaticPageData::class)]
    #[Returns(shape: ['id' => 'string', 'slug' => 'string', 'title' => 'string', 'published' => 'bool', 'visibility' => 'string', 'blocks' => 'object[]'])]
    public function __invoke(Request $request, string $slug, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $request->merge(['slug' => $slug]);
        $data = UpdateStaticPageData::from($request);

        $page = $dispatcher->query(EditableStaticPagesQuery::class, [(string) $brand->getKey()])->where('slug', $slug)->first()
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
