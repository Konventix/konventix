<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Resources\Queries\MySeatClaimQuery;
use Konventix\Resources\Support\SeatPickerReader;

/**
 * The picker's 15-second poll (design §7.4): plain JSON, the same
 * `PlanAvailabilityData` the page was rendered with, behind the same
 * ownership check (`MySeatClaimQuery`, 404 for anybody else). Not an Inertia
 * partial reload — the page keeps the person's selection in local state and
 * only wants the map, and a JSON endpoint is what `useHttp` is for (Inertia
 * v3). Same shape as `WaitingRoomController::status()`.
 */
final class SeatAvailabilityController
{
    public function show(string $registration, ActionDispatcher $dispatcher, SeatPickerReader $reader): JsonResponse
    {
        $claim = $dispatcher->query(MySeatClaimQuery::class, $registration)->firstOrFail();

        return response()->json($reader->availability($claim));
    }
}
