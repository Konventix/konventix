<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Platform\Actions\CreateStaticPage;
use Konventix\Platform\Actions\DeleteStaticPage;
use Konventix\Platform\Actions\SaveStaticPage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Api\PlatformStaticPageData;
use Konventix\Platform\Data\Api\PlatformStaticPageRowData;
use Konventix\Platform\Data\CreateStaticPageData;
use Konventix\Platform\Data\UpdateStaticPageData;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Queries\EditableStaticPagesQuery;
use Konventix\Platform\Queries\StaticPagesAdminQuery;

/**
 * A brand's static pages by slug: the page list, one page, the upsert and the
 * delete, over the console's own Queries and Actions (`SaveStaticPage`
 * validates and cleans the blocks exactly as the composer's save does, which
 * is what keeps markup a visitor will see out of reach of a stray payload).
 * The slug and the brand are the route's.
 */
final class StaticPageController
{
    #[Endpoint(summary: 'List the pages of a brand by title', query: ['search' => 'string'])]
    #[Returns(list: true, data: PlatformStaticPageRowData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $request->validate(['search' => ['nullable', 'string', 'max:80']]);
        $brand = $request->attributes->get('brand');

        $page = $dispatcher->query(StaticPagesAdminQuery::class, [(string) $brand->getKey()], $request->filled('search') ? $request->string('search')->trim()->toString() : null)
            ->orderBy('title')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (StaticPage $row): array => PlatformStaticPageRowData::ofModel($row)->toArray());
    }

    #[Endpoint(summary: 'Show a page with its blocks', errors: ['not_found'])]
    #[Returns(data: PlatformStaticPageData::class)]
    public function show(Request $request, string $slug, ActionDispatcher $dispatcher): JsonResponse
    {
        return response()->json(['data' => PlatformStaticPageData::ofModel($this->find($request, $slug, $dispatcher))->toArray()]);
    }

    #[Endpoint(summary: 'Create or replace a static page by slug', errors: ['validation_failed'], request: UpdateStaticPageData::class)]
    #[Returns(data: PlatformStaticPageData::class)]
    public function upsert(Request $request, string $slug, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $request->merge(['slug' => $slug]);
        $data = UpdateStaticPageData::from($request);

        $page = $dispatcher->query(EditableStaticPagesQuery::class, [(string) $brand->getKey()])->where('slug', $slug)->first()
            ?? $dispatcher->dispatch(CreateStaticPage::class, $brand, CreateStaticPageData::from(['title' => $data->title, 'slug' => $slug]));

        $page = $dispatcher->dispatch(SaveStaticPage::class, $page, $data);

        return response()->json(['data' => PlatformStaticPageData::ofModel($page)->toArray()]);
    }

    #[Endpoint(summary: 'Delete a page', errors: ['not_found'], noContent: true)]
    public function destroy(Request $request, string $slug, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteStaticPage::class, $this->find($request, $slug, $dispatcher));

        return response()->noContent();
    }

    private function find(Request $request, string $slug, ActionDispatcher $dispatcher): StaticPage
    {
        $brand = $request->attributes->get('brand');

        return $dispatcher->query(StaticPagesAdminQuery::class, [(string) $brand->getKey()])->where('slug', $slug)->firstOrFail();
    }
}
