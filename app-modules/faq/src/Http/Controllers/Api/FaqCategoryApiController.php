<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers\Api;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Faq\Actions\UpsertFaqCategory;
use Konventix\Faq\Data\FaqCategoryUpsertData;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Providers\FaqServiceProvider;
use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * FAQ categories through the Token API (#461): the migration wrapper upserts
 * them by `reference` and reads them back to verify. The brand is the path's
 * `{brand}` slug, resolved by `ResolveApiBrand`.
 */
final class FaqCategoryApiController
{
    #[Endpoint(summary: 'List the FAQ categories of the brand', query: ['limit' => 'int'])]
    #[Returns(list: true, shape: self::SHAPE)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(FaqCategoriesQuery::class, [(string) $this->brand($request)->getKey()])
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (FaqCategory $category): array => self::map($category));
    }

    /**
     * Create or update by `reference`: 201 for a new category, 200 for an
     * existing one. Two concurrent first creations of one reference meet the
     * unique index; the loser gets a 409 and retries as an update.
     */
    #[Endpoint(summary: 'Create a FAQ category, or update the one with the same reference', errors: ['validation_failed', 'http_409'], request: FaqCategoryUpsertData::class)]
    #[Returns(shape: self::SHAPE, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        try {
            $result = $dispatcher->dispatch(UpsertFaqCategory::class, $this->brand($request), FaqCategoryUpsertData::validateAndCreate($request->all()));
        } catch (UniqueConstraintViolationException) {
            abort(409, 'A category with this reference was created concurrently; retry.');
        }

        return response()->json(['data' => self::map($result['category'])], $result['created'] ? 201 : 200);
    }

    public const array SHAPE = [
        'id' => 'string',
        'reference' => '?string',
        'slug' => 'string',
        'title' => 'string',
        'position' => 'int',
        'published' => 'bool',
    ];

    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // Reads honour the module gate like the writes (which the Action refuses with a 403).
        abort_unless(app(ModuleGate::class)->isActiveForBrand(FaqServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return $brand;
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(FaqCategory $category): array
    {
        return [
            'id' => (string) $category->getKey(),
            'reference' => $category->reference,
            'slug' => $category->slug,
            'title' => $category->title,
            'position' => $category->position,
            'published' => $category->published_at !== null,
        ];
    }
}
