<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Resources\Data\SeatLocationData;
use Konventix\Resources\Data\SeatLocationRequestData;
use Konventix\Resources\Queries\SeatLocationQuery;
use Konventix\Resources\Support\SeatAssignmentReader;
use Konventix\Resources\Support\SeatLocationReader;

/**
 * Operator console: the places of some tickets and people at one event
 * (D-RES-04, F3c), for the seat locator the admission and competition
 * check-in desks carry in their slots (`resources/SeatLocatorPanel`). Read
 * through `SeatLocationQuery` (`view-resources`, console scope): no capability
 * is a 403, asked first, and an event outside the console scope reads as 404.
 * The controller decides nothing; `SeatLocationReader` finds the places.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class SeatLocationController
{
    public function __invoke(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, SeatAssignmentReader $window, SeatLocationReader $reader): JsonResponse
    {
        $bookings = $dispatcher->query(SeatLocationQuery::class, $scope->brandIds(), $event);
        $eventWindow = $window->window($event, $scope->brandIds());
        $asked = SeatLocationRequestData::validateAndCreate($request->query());

        return response()->json(new SeatLocationData(
            admissions: $reader->ofAdmissions($bookings, $eventWindow->brand_id, $event, $asked->admissions),
            users: $reader->ofUsers($bookings, $eventWindow->brand_id, $event, $asked->users),
        ));
    }
}
