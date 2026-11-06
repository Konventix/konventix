<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers\Api;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Faq\Actions\DeleteFaqCategory;
use Konventix\Faq\Actions\ReorderFaqCategories;
use Konventix\Faq\Actions\UpdateFaqCategory;
use Konventix\Faq\Actions\UpsertFaqCategory;
use Konventix\Faq\Data\FaqCategoryApiData;
use Konventix\Faq\Data\FaqCategoryInput;
use Konventix\Faq\Data\FaqCategoryUpsertData;
use Konventix\Faq\Http\Controllers\Api\Concerns\ResolvesFaqRows;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * FAQ categories through the Token API (#461): the migration wrapper upserts
 * them by `reference` and reads them back to verify. The brand is the path's
 * `{brand}` slug, resolved by `ResolveApiBrand`.
 */
final class FaqCategoryApiController
{
    use ResolvesFaqRows;

    #[Endpoint(summary: 'List the FAQ categories of the brand', query: ['limit' => 'int'])]
    #[Returns(list: true, data: FaqCategoryApiData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(FaqCategoriesQuery::class, [(string) $this->brand($request)->getKey()])
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (FaqCategory $category): array => FaqCategoryApiData::ofModel($category)->toArray());
    }

    /**
     * Create or update by `reference`: 201 for a new category, 200 for an
     * existing one. Two concurrent first creations of one reference meet the
     * unique index; the loser gets a 409 and retries as an update.
     */
    #[Endpoint(summary: 'Create a FAQ category, or update the one with the same reference', errors: ['validation_failed', 'http_409'], request: FaqCategoryUpsertData::class)]
    #[Returns(data: FaqCategoryApiData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        try {
            $result = $dispatcher->dispatch(UpsertFaqCategory::class, $this->brand($request), FaqCategoryUpsertData::validateAndCreate($request->all()));
        } catch (UniqueConstraintViolationException) {
            abort(409, 'A category with this reference was created concurrently; retry.');
        }

        return response()->json(['data' => FaqCategoryApiData::ofModel($result['category'])->toArray()], $result['created'] ? 201 : 200);
    }

    /** The whole form again, as in the console; a blank slug keeps the current one. */
    #[Endpoint(summary: 'Change a FAQ category', errors: ['validation_failed'], request: FaqCategoryInput::class)]
    #[Returns(data: FaqCategoryApiData::class)]
    public function update(Request $request, string $category, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->category($request, $dispatcher, $category);

        $updated = $dispatcher->dispatch(UpdateFaqCategory::class, $model, FaqCategoryInput::validateAndCreate($request->all()));

        return response()->json(['data' => FaqCategoryApiData::ofModel($updated)->toArray()]);
    }

    #[Endpoint(summary: 'Delete a FAQ category; with questions in it only when withEntries is true, and they go too', errors: ['validation_failed'], query: ['withEntries' => 'bool'], noContent: true)]
    public function destroy(Request $request, string $category, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteFaqCategory::class, $this->category($request, $dispatcher, $category), $request->boolean('withEntries'));

        return response()->noContent();
    }

    #[Endpoint(summary: 'Publish a FAQ category on the help page')]
    #[Returns(data: FaqCategoryApiData::class)]
    public function publish(Request $request, string $category, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->category($request, $dispatcher, $category);

        $updated = $dispatcher->dispatch(UpdateFaqCategory::class, $model, FaqCategoryInput::ofCategory($model, published: true));

        return response()->json(['data' => FaqCategoryApiData::ofModel($updated)->toArray()]);
    }

    #[Endpoint(summary: 'Take a FAQ category off the help page')]
    #[Returns(data: FaqCategoryApiData::class)]
    public function unpublish(Request $request, string $category, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->category($request, $dispatcher, $category);

        $updated = $dispatcher->dispatch(UpdateFaqCategory::class, $model, FaqCategoryInput::ofCategory($model, published: false));

        return response()->json(['data' => FaqCategoryApiData::ofModel($updated)->toArray()]);
    }

    /** Every category of the brand, in the new order. */
    #[Endpoint(summary: 'Put the brand\'s FAQ categories in order', errors: ['validation_failed'], requestShape: ['ids' => 'string[]'], noContent: true)]
    public function reorder(Request $request, ActionDispatcher $dispatcher): Response
    {
        $brandId = (string) $this->brand($request)->getKey();
        $dispatcher->query(FaqCategoriesQuery::class, [$brandId]);
        $ids = $request->validate(['ids' => ['present', 'array'], 'ids.*' => ['ulid']])['ids'];

        $dispatcher->dispatch(ReorderFaqCategories::class, $brandId, array_values($ids));

        return response()->noContent();
    }
}
