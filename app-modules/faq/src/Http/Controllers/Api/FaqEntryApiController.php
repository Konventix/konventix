<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers\Api;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Faq\Actions\DeleteFaqEntry;
use Konventix\Faq\Actions\ReorderFaqEntries;
use Konventix\Faq\Actions\UpdateFaqEntry;
use Konventix\Faq\Actions\UpsertFaqEntry;
use Konventix\Faq\Data\FaqEntryApiData;
use Konventix\Faq\Data\FaqEntryInput;
use Konventix\Faq\Data\FaqEntryUpsertData;
use Konventix\Faq\Http\Controllers\Api\Concerns\ResolvesFaqRows;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Queries\FaqEntriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * FAQ questions through the Token API (#461): the migration wrapper upserts
 * them by `reference` (images included) and reads them back to verify.
 */
final class FaqEntryApiController
{
    use ResolvesFaqRows;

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
    #[Returns(list: true, data: FaqEntryApiData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $category = $request->validate(['category' => ['nullable', 'string', 'max:120']])['category'] ?? null;
        $brandId = (string) $this->brand($request)->getKey();

        $page = $dispatcher->query(FaqEntriesQuery::class, [$brandId], $category)
            ->with('category')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (FaqEntry $entry): array => FaqEntryApiData::ofModel($entry)->toArray());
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

    /** The whole form again, as in the console; a blank slug keeps the current one, a `categoryId` moves the question. */
    #[Endpoint(summary: 'Change a FAQ question', errors: ['validation_failed'], request: FaqEntryInput::class)]
    #[Returns(data: FaqEntryApiData::class)]
    public function update(Request $request, string $entry, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->entry($request, $dispatcher, $entry);

        $updated = $dispatcher->dispatch(UpdateFaqEntry::class, $model, FaqEntryInput::validateAndCreate($request->all()));

        return response()->json(['data' => FaqEntryApiData::ofModel($updated->load('category'))->toArray()]);
    }

    #[Endpoint(summary: 'Delete a FAQ question', noContent: true)]
    public function destroy(Request $request, string $entry, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteFaqEntry::class, $this->entry($request, $dispatcher, $entry));

        return response()->noContent();
    }

    #[Endpoint(summary: 'Publish a FAQ question on the help page')]
    #[Returns(data: FaqEntryApiData::class)]
    public function publish(Request $request, string $entry, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->entry($request, $dispatcher, $entry);

        $updated = $dispatcher->dispatch(UpdateFaqEntry::class, $model, FaqEntryInput::ofEntry($model, published: true));

        return response()->json(['data' => FaqEntryApiData::ofModel($updated->load('category'))->toArray()]);
    }

    #[Endpoint(summary: 'Take a FAQ question off the help page')]
    #[Returns(data: FaqEntryApiData::class)]
    public function unpublish(Request $request, string $entry, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->entry($request, $dispatcher, $entry);

        $updated = $dispatcher->dispatch(UpdateFaqEntry::class, $model, FaqEntryInput::ofEntry($model, published: false));

        return response()->json(['data' => FaqEntryApiData::ofModel($updated->load('category'))->toArray()]);
    }

    /** Every question of the category, in the new order. */
    #[Endpoint(summary: 'Put the questions of a FAQ category in order', errors: ['validation_failed'], requestShape: ['ids' => 'string[]'], noContent: true)]
    public function reorder(Request $request, string $category, ActionDispatcher $dispatcher): Response
    {
        $model = $this->category($request, $dispatcher, $category);
        $ids = $request->validate(['ids' => ['present', 'array'], 'ids.*' => ['ulid']])['ids'];

        $dispatcher->dispatch(ReorderFaqEntries::class, $model, array_values($ids));

        return response()->noContent();
    }
}
