<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Event\Actions\CreateVenue;
use Konventix\Event\Actions\UpdateVenue;
use Konventix\Event\Data\VenueApiData;
use Konventix\Event\Data\VenueData;
use Konventix\Event\Http\Controllers\Api\Concerns\ResolvesApiEvents;
use Konventix\Event\Queries\ManagedVenuesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

final class VenueController
{
    use ResolvesApiEvents;

    /** Create, or update the brand's venue with the same slug. */
    #[Endpoint(summary: 'Create a venue, or answer the one with the same slug', errors: ['validation_failed'], request: VenueData::class)]
    #[Returns(data: VenueApiData::class, status: 201)]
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

        return response()->json(['data' => VenueApiData::ofModel($venue)->toArray()], $existing === null ? 201 : 200);
    }

    /** The venue by id or `slug:<x>`, the whole form sent again, as in the console. */
    #[Endpoint(summary: 'Change a venue', errors: ['validation_failed'], request: VenueData::class)]
    #[Returns(data: VenueApiData::class)]
    public function update(Request $request, string $venue, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->byKey($dispatcher->query(ManagedVenuesQuery::class), $venue);

        $updated = $dispatcher->dispatch(UpdateVenue::class, $model, VenueData::validateAndCreate($request->all()));

        return response()->json(['data' => VenueApiData::ofModel($updated)->toArray()]);
    }
}
