<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers\Api;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Faq\Actions\UpsertFaqEntry;
use Konventix\Faq\Data\FaqEntryUpsertData;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Providers\FaqServiceProvider;
use Konventix\Faq\Queries\FaqEntriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * FAQ questions through the Token API (#461): the migration wrapper upserts
 * them by `reference` (images included) and reads them back to verify.
 */
final class FaqEntryApiController
{
    public const array ITEM_SHAPE = [
        'id' => 'string',
        'reference' => '?string',
        'categoryReference' => '?string',
        'question' => 'string',
        'slug' => 'string',
        'answer' => 'string',
        'visibility' => 'string',
        'position' => 'int',
        'published' => 'bool',
    ];

    public const array UPSERT_SHAPE = [
        'id' => 'string',
        'reference' => '?string',
        'slug' => 'string',
        'categoryReference' => '?string',
        'position' => 'int',
        'published' => 'bool',
        'images' => 'object',
    ];

    #[Endpoint(summary: 'List the FAQ questions of the brand', errors: ['validation_failed'], query: ['limit' => 'int', 'category' => 'string'])]
    #[Returns(list: true, shape: self::ITEM_SHAPE)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $category = $request->validate(['category' => ['nullable', 'string', 'max:120']])['category'] ?? null;
        $brandId = (string) $this->brand($request)->getKey();

        $page = $dispatcher->query(FaqEntriesQuery::class, [$brandId])
            ->when($category !== null, fn ($query) => $query->whereIn(
                'category_id',
                FaqCategory::withoutBrandScope()->forBrand($brandId)->where('reference', $category)->select('id'),
            ))
            ->with('category')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (FaqEntry $entry): array => [
            'id' => (string) $entry->getKey(),
            'reference' => $entry->reference,
            'categoryReference' => $entry->category->reference,
            'question' => $entry->question,
            'slug' => $entry->slug,
            'answer' => $entry->answer,
            'visibility' => $entry->visibility->value,
            'position' => $entry->position,
            'published' => $entry->isPublished(),
        ]);
    }

    /**
     * Create or update by `reference`: 201 for a new question, 200 for an
     * existing one. `images` maps each image name to its media id; a re-run
     * answers the ids of the first run.
     */
    #[Endpoint(summary: 'Create a FAQ question with its images, or update the one with the same reference', errors: ['validation_failed', 'http_409'], request: FaqEntryUpsertData::class)]
    #[Returns(shape: self::UPSERT_SHAPE, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        try {
            $result = $dispatcher->dispatch(
                UpsertFaqEntry::class,
                $this->brand($request),
                FaqEntryUpsertData::validateAndCreate($request->all()),
                $request->boolean('dryRun'),
            );
        } catch (UniqueConstraintViolationException) {
            abort(409, 'A question with this reference was created concurrently; retry.');
        }

        /** @var FaqEntry $entry */
        $entry = $result['entry'];

        return response()->json(['data' => [
            'id' => (string) $entry->getKey(),
            'reference' => $entry->reference,
            'slug' => $entry->slug,
            'categoryReference' => $entry->category->reference,
            'position' => $entry->position,
            'published' => $entry->isPublished(),
            'images' => (object) $result['images'],
        ]], $result['created'] ? 201 : 200);
    }

    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // Reads honour the module gate like the writes (which the Action refuses with a 403).
        abort_unless(app(ModuleGate::class)->isActiveForBrand(FaqServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return $brand;
    }
}
