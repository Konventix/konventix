<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Registration\Actions\ArchiveEntryCondition;
use Konventix\Registration\Actions\CreateEntryCondition;
use Konventix\Registration\Actions\UpdateEntryCondition;
use Konventix\Registration\Data\EntryConditionData;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Queries\EntryConditionQuery;
use Konventix\Registration\Queries\EntryConditionsQuery;

/**
 * The token API's entry conditions (#738): what a reduced fare rests on
 * (ADR-0066), the console's list and editor
 * (`Admin\EntryConditionAdminController`) over the same Queries and Actions,
 * all behind `registration.manage-entry-conditions` (D-REG-24). A condition
 * is found through `EntryConditionQuery` inside the path's brand, so another
 * brand's is a 404. There is no delete: a condition is archived, never
 * deleted (spec §4.2), and nothing here unarchives one.
 */
final class EntryConditionApiController
{
    #[Endpoint(summary: 'List the entry conditions of a brand by name', query: ['event' => 'string', 'search' => 'string', 'archived' => 'string'])]
    #[Returns(list: true, data: EntryConditionData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $filters = $request->validate([
            'event' => ['nullable', 'ulid'],
            'search' => ['nullable', 'string', 'max:200'],
            'archived' => ['nullable', 'in:yes'],
        ]);

        $page = $dispatcher->query(
            EntryConditionsQuery::class,
            [$this->brandId($request)],
            $filters['event'] ?? null,
            $filters['search'] ?? null,
            ($filters['archived'] ?? null) === 'yes',
        )
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (EntryCondition $condition): array => EntryConditionData::fromModel($condition)->toArray());
    }

    #[Endpoint(summary: 'Create an entry condition', errors: ['validation_failed'], request: EntryConditionData::class)]
    #[Returns(data: EntryConditionData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        /** @var EntryCondition $condition */
        $condition = $dispatcher->dispatch(CreateEntryCondition::class, $this->brandId($request), EntryConditionData::validateAndCreate($request->all()));

        return response()->json(['data' => EntryConditionData::fromModel($condition)->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace an entry condition; past declarations keep the wording they were shown', errors: ['validation_failed'], request: EntryConditionData::class)]
    #[Returns(data: EntryConditionData::class)]
    public function update(Request $request, string $entryCondition, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->condition($request, $dispatcher, $entryCondition);

        /** @var EntryCondition $condition */
        $condition = $dispatcher->dispatch(UpdateEntryCondition::class, $model, EntryConditionData::validateAndCreate($request->all()));

        return response()->json(['data' => EntryConditionData::fromModel($condition)->toArray()]);
    }

    #[Endpoint(summary: 'Archive an entry condition; it leaves the type editor and stays on the declarations that used it')]
    #[Returns(data: EntryConditionData::class)]
    public function archive(Request $request, string $entryCondition, ActionDispatcher $dispatcher): JsonResponse
    {
        /** @var EntryCondition $condition */
        $condition = $dispatcher->dispatch(ArchiveEntryCondition::class, $this->condition($request, $dispatcher, $entryCondition));

        return response()->json(['data' => EntryConditionData::fromModel($condition)->toArray()]);
    }

    /**
     * Through `EntryConditionQuery` (`manage-entry-conditions`) inside the
     * path's brand: a malformed id and another brand's row are a 404, a token
     * without the capability a 403.
     */
    private function condition(Request $request, ActionDispatcher $dispatcher, string $key): EntryCondition
    {
        abort_unless(Str::isUlid($key), 404);

        return $dispatcher->query(EntryConditionQuery::class, [$this->brandId($request)])->whereKey($key)->firstOrFail();
    }

    private function brandId(Request $request): string
    {
        return (string) $request->attributes->get('brand')->getKey();
    }
}
