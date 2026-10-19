<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Event\Actions\CreateVenue;
use Konventix\Event\Actions\UpdateVenue;
use Konventix\Event\Data\VenueData;
use Konventix\Event\Queries\ManagedVenuesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

final class VenueController
{
    /** Create, or update the brand's venue with the same slug. */
    #[Endpoint(summary: 'Create a venue, or answer the one with the same slug', errors: ['validation_failed'], request: VenueData::class)]
    #[Returns(shape: ['id' => 'string', 'slug' => 'string', 'name' => 'string'], status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        // A slug-less POST would create a duplicate on every replay.
        $request->validate(['slug' => ['required', 'string']]);
        $data = VenueData::from($request);
        $existing = $dispatcher->query(ManagedVenuesQuery::class)->where('slug', $data->slug)->first();

        $venue = $existing === null
            ? $dispatcher->dispatch(CreateVenue::class, (string) $brand->getKey(), $data)
            : $dispatcher->dispatch(UpdateVenue::class, $existing, $data);

        return response()->json(['data' => ['id' => $venue->id, 'slug' => $venue->slug, 'name' => $venue->name]], $existing === null ? 201 : 200);
    }
}
