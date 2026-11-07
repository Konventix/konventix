<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Registration\Actions\CreateQuota;
use Konventix\Registration\Actions\Imports\ImportRegistrationType;
use Konventix\Registration\Actions\LinkQuotaToTypes;
use Konventix\Registration\Actions\UpdateQuota;
use Konventix\Registration\Data\QuotaApiData;
use Konventix\Registration\Data\QuotaCoverageApiData;
use Konventix\Registration\Data\QuotaData;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Queries\ApiQuotaQuery;
use Konventix\Registration\Queries\QuotasQuery;

/**
 * The token API's quotas (ADR-0073). ADR-0015 (addendum §2.3): the linked
 * quota is found through `ApiQuotaQuery` (`manage-quotas`); writes go
 * through the dispatcher and answer with what the Action returned.
 */
final class QuotaController
{
    #[Endpoint(summary: 'List the quotas of the brand')]
    #[Returns(list: true, data: QuotaCoverageApiData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(QuotasQuery::class)
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Quota $quota): array => QuotaCoverageApiData::ofQuota($quota)->toArray());
    }

    #[Endpoint(summary: 'Create a quota', errors: ['validation_failed'], request: QuotaData::class)]
    #[Returns(data: QuotaApiData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        /** @var Quota $quota */
        $quota = $dispatcher->dispatch(CreateQuota::class, $request->attributes->get('brand')->getKey(), QuotaData::validateAndCreate($request->all()));

        return response()->json(['data' => QuotaApiData::ofModel($quota)->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace the registration types a quota covers', errors: ['validation_failed'], requestShape: ['registrationTypes' => 'string[]'], query: ['source' => 'string'])]
    #[Returns(data: QuotaCoverageApiData::class)]
    public function link(Request $request, string $quota, ActionDispatcher $dispatcher, ExternalReferences $references): JsonResponse
    {
        $entries = $request->input('registrationTypes');
        if (! is_array($entries) || ! array_is_list($entries) || collect($entries)->contains(fn ($e) => ! is_string($e) || $e === '')) {
            throw ValidationException::withMessages(['registrationTypes' => 'registrationTypes must be a list of type ids or ref:<reference>.']);
        }

        $brand = $request->attributes->get('brand');
        $source = (string) $request->query('source', '');
        $ids = [];
        foreach ($entries as $entry) {
            if (str_starts_with($entry, 'ref:')) {
                if ($source === '') {
                    throw ValidationException::withMessages(['source' => 'source is required when a registrationTypes entry uses ref:.']);
                }
                $ids[] = $references->find($source, ImportRegistrationType::ENTITY, substr($entry, 4), $brand->getKey()) ?? abort(404);
            } else {
                abort_unless(Str::isUlid($entry), 404);
                $ids[] = $entry;
            }
        }

        abort_unless(Str::isUlid($quota), 404);
        $found = $dispatcher->query(ApiQuotaQuery::class, $quota)->firstOrFail();

        /** @var Quota $model */
        $model = $dispatcher->dispatch(LinkQuotaToTypes::class, $found, array_values(array_unique($ids)));

        return response()->json(['data' => QuotaCoverageApiData::ofQuota($model)->toArray()]);
    }

    #[Endpoint(summary: 'Rename a quota or move its capacity; capacity cannot go below what is taken', errors: ['validation_failed'], request: QuotaData::class)]
    #[Returns(data: QuotaApiData::class)]
    public function update(Request $request, string $quota, ActionDispatcher $dispatcher): JsonResponse
    {
        abort_unless(Str::isUlid($quota), 404);
        $found = $dispatcher->query(ApiQuotaQuery::class, $quota)->firstOrFail();

        /** @var Quota $model */
        $model = $dispatcher->dispatch(UpdateQuota::class, $found, QuotaData::validateAndCreate($request->all()));

        return response()->json(['data' => QuotaApiData::ofModel($model)->toArray()]);
    }
}
