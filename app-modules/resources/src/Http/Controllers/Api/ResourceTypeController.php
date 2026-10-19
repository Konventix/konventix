<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Api;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Resources\Actions\CreateResourceType;
use Konventix\Resources\Actions\UpdateResourceType;
use Konventix\Resources\Data\ResourceTypeData;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\ApiEventWindowQuery;
use Konventix\Resources\Queries\ApiTypeEventWindowQuery;
use Konventix\Resources\Queries\ManagedResourceTypesQuery;
use Konventix\Resources\Queries\ResourceTypesQuery;

final class ResourceTypeController
{
    #[Endpoint(summary: 'List the resource categories of an event')]
    #[Returns(list: true, shape: ['id' => 'string', 'slug' => 'string', 'name' => 'string', 'mode' => 'string'])]
    public function index(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        abort_unless($dispatcher->query(ApiEventWindowQuery::class, $event)->exists(), 404);

        $page = $dispatcher->query(ResourceTypesQuery::class, $event)
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (ResourceType $type): array => self::map($type));
    }

    /**
     * Create or update by slug: 201 when the category is new, 200 when the
     * slug already exists for the event. Two concurrent creations of one slug
     * meet the unique index (brand, event, slug); the loser gets a 409 and
     * retries as an update.
     */
    #[Endpoint(summary: 'Create a resource category, or answer the one with the same slug', errors: ['validation_failed', 'http_409'], request: ResourceTypeData::class)]
    #[Returns(shape: ['id' => 'string', 'slug' => 'string', 'name' => 'string', 'mode' => 'string'], status: 201)]
    public function store(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        abort_unless($dispatcher->query(ApiTypeEventWindowQuery::class, $event)->exists(), 404);

        $data = ResourceTypeData::validateAndCreate([...$request->all(), 'eventId' => $event]);
        $existing = $dispatcher->query(ManagedResourceTypesQuery::class, $event)->where('slug', $data->slug)->first();

        try {
            $type = $existing === null
                ? $dispatcher->dispatch(CreateResourceType::class, (string) $brand->getKey(), $data)
                : $dispatcher->dispatch(UpdateResourceType::class, $existing, $data);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'A category with this slug was created concurrently; retry.');
        }

        return response()->json(['data' => self::map($type)], $existing === null ? 201 : 200);
    }

    /**
     * @return array{id: string, slug: string, name: string, mode: string}
     */
    private static function map(ResourceType $type): array
    {
        return ['id' => (string) $type->getKey(), 'slug' => $type->slug, 'name' => $type->name, 'mode' => $type->mode->value];
    }
}
