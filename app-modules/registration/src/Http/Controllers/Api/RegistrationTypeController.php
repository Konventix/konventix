<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Imports\BatchRunner;
use Konventix\Registration\Actions\CreateRegistrationType;
use Konventix\Registration\Actions\DeleteUnusedRegistrationType;
use Konventix\Registration\Actions\Imports\ImportRegistrationType;
use Konventix\Registration\Actions\UpdateRegistrationType;
use Konventix\Registration\Data\Imports\ImportRegistrationTypeData;
use Konventix\Registration\Data\RegistrationTypeApiData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\ApiEventQuery;
use Konventix\Registration\Queries\ApiImportEventQuery;
use Konventix\Registration\Queries\ApiManagedEventQuery;
use Konventix\Registration\Queries\ApiRegistrationTypeQuery;
use Konventix\Registration\Queries\RegistrationTypesQuery;

/**
 * The token API's registration types (ADR-0073). ADR-0015 (addendum §2.3):
 * the event and the type are found through Queries carrying the route's
 * capability; writes go through the dispatcher and answer with what the
 * Action returned.
 */
final class RegistrationTypeController
{
    #[Endpoint(summary: 'List the registration types of an event')]
    #[Returns(list: true, data: RegistrationTypeApiData::class)]
    public function index(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $dispatcher->query(ApiEventQuery::class, $event)->firstOrFail();
        $page = $dispatcher->query(RegistrationTypesQuery::class, $summary->event_id)
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (RegistrationType $type): array => RegistrationTypeApiData::ofModel($type)->toArray());
    }

    #[Endpoint(summary: 'Create a registration type for an event', errors: ['validation_failed'], request: RegistrationTypeData::class)]
    #[Returns(data: RegistrationTypeApiData::class, status: 201)]
    public function store(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        // The event is the path's, found inside the token's brand (the console takes it from the form and never checks it).
        $summary = $dispatcher->query(ApiManagedEventQuery::class, $event)->firstOrFail();

        /** @var RegistrationType $model */
        $model = $dispatcher->dispatch(
            CreateRegistrationType::class,
            (string) $request->attributes->get('brand')->getKey(),
            RegistrationTypeData::validateAndCreate([...$request->all(), 'eventId' => $summary->event_id]),
        );

        return response()->json(['data' => RegistrationTypeApiData::ofModel($model)->toArray()], 201);
    }

    #[Endpoint(summary: 'Update a registration type', errors: ['validation_failed'], request: RegistrationTypeData::class)]
    #[Returns(data: RegistrationTypeApiData::class)]
    public function update(Request $request, string $type, ActionDispatcher $dispatcher): JsonResponse
    {
        /** @var RegistrationType $model */
        $model = $dispatcher->dispatch(
            UpdateRegistrationType::class, $this->type($dispatcher, $type), RegistrationTypeData::validateAndCreate($request->all()),
        );

        return response()->json(['data' => RegistrationTypeApiData::ofModel($model)->toArray()]);
    }

    #[Endpoint(summary: 'Delete an unused registration type', errors: ['in_use'], noContent: true)]
    public function destroy(string $type, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteUnusedRegistrationType::class, $this->type($dispatcher, $type));

        return response()->noContent();
    }

    #[Endpoint(summary: 'Import registration types of an event, one result per item', errors: ['validation_failed', 'http_422'], request: ImportRegistrationTypeData::class, items: true, query: ['source' => 'string!'])]
    #[Returns(batch: true)]
    public function import(Request $request, string $event, BatchRunner $batches, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $source = (string) $request->query('source', '');
        abort_if($source === '', 422, 'source is required');
        $summary = $dispatcher->query(ApiImportEventQuery::class, $event)->firstOrFail();

        return $batches->respond($batches->run(
            (array) $request->input('items', []),
            fn (array $item, int $index) => $dispatcher->dispatch(
                ImportRegistrationType::class, $brand, $summary, $source, ImportRegistrationTypeData::validateAndCreate($item), $index,
            ),
        ));
    }

    /**
     * Through `ApiRegistrationTypeQuery` (`manage-registration-types`): a
     * malformed id is a 404, a token without the capability a 403, an
     * unknown or foreign type a 404.
     */
    private function type(ActionDispatcher $dispatcher, string $key): RegistrationType
    {
        abort_unless(Str::isUlid($key), 404);

        return $dispatcher->query(ApiRegistrationTypeQuery::class, $key)->firstOrFail();
    }
}
