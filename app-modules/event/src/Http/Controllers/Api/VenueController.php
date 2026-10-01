<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Event\Actions\CreateVenue;
use Konventix\Event\Actions\UpdateVenue;
use Konventix\Event\Data\VenueData;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Authorization\ActionDispatcher;

final class VenueController
{
    /** Create, or update the brand's venue with the same slug. */
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        // A slug-less POST would create a duplicate on every replay.
        $request->validate(['slug' => ['required', 'string']]);
        $data = VenueData::from($request);
        $existing = Venue::query()->where('slug', $data->slug)->first();

        $venue = $existing === null
            ? $dispatcher->dispatch(CreateVenue::class, (string) $brand->getKey(), $data)
            : $dispatcher->dispatch(UpdateVenue::class, $existing, $data);

        return response()->json(['data' => ['id' => $venue->id, 'slug' => $venue->slug, 'name' => $venue->name]], $existing === null ? 201 : 200);
    }
}
