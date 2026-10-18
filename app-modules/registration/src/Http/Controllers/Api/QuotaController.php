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
    #[Returns(list: true, shape: ['id' => 'string', 'name' => 'string', 'capacity' => 'int', 'consumed' => 'int', 'resourceTypeId' => '?string', 'registrationTypeIds' => 'string[]'])]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(QuotasQuery::class)
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Quota $quota): array => self::map($quota) + [
            'registrationTypeIds' => $quota->registrationTypes->pluck('id')->sort()->values()->all(),
        ]);
    }

    #[Endpoint(summary: 'Create a quota', errors: ['validation_failed'], request: QuotaData::class)]
    #[Returns(shape: ['id' => 'string', 'name' => 'string', 'capacity' => 'int', 'consumed' => 'int', 'resourceTypeId' => '?string'], status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        /** @var Quota $quota */
        $quota = $dispatcher->dispatch(CreateQuota::class, $request->attributes->get('brand')->getKey(), QuotaData::validateAndCreate($request->all()));

        return response()->json(['data' => self::map($quota)], 201);
    }

    #[Endpoint(summary: 'Replace the registration types a quota covers', errors: ['validation_failed'], requestShape: ['registrationTypes' => 'string[]'], query: ['source' => 'string'])]
    #[Returns(shape: ['id' => 'string', 'name' => 'string', 'capacity' => 'int', 'consumed' => 'int', 'resourceTypeId' => '?string', 'registrationTypeIds' => 'string[]'])]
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

        return response()->json(['data' => self::map($model) + [
            'registrationTypeIds' => $model->registrationTypes->pluck('id')->sort()->values()->all(),
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(Quota $quota): array
    {
        return [
            'id' => $quota->id,
            'name' => $quota->name,
            'capacity' => $quota->capacity,
            'consumed' => $quota->consumed,
            'resourceTypeId' => $quota->resource_type_id,
        ];
    }
}
