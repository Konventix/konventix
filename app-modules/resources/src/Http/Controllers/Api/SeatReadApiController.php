<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Resources\Data\BookingPlaceOptionsData;
use Konventix\Resources\Data\ClaimPlaceOptionsData;
use Konventix\Resources\Data\RowTargetsData;
use Konventix\Resources\Data\SeatLocationData;
use Konventix\Resources\Data\SeatLocationRequestData;
use Konventix\Resources\Data\SeatStatsData;
use Konventix\Resources\Data\UnplacedClaimsData;
use Konventix\Resources\Http\Controllers\Api\Concerns\ResolvesSeatingRows;
use Konventix\Resources\Queries\BookingPlaceOptionsQuery;
use Konventix\Resources\Queries\ClaimPlaceOptionsQuery;
use Konventix\Resources\Queries\EventPlanSeatsQuery;
use Konventix\Resources\Queries\RowMoveTargetsQuery;
use Konventix\Resources\Queries\SeatLocationQuery;
use Konventix\Resources\Queries\UnplacedClaimsQuery;
use Konventix\Resources\Support\RowTicketsReader;
use Konventix\Resources\Support\SeatAssignmentReader;
use Konventix\Resources\Support\SeatLocationReader;

/**
 * What the seat console reads, through the token API (#739): the event
 * dashboard's seat figures, the claims that need an organiser's hand, the seats
 * of some tickets or people, and the options behind the placement, move and
 * row dialogs. Every answer comes from the console's own Query
 * (`EventPlanSeatsQuery`, `UnplacedClaimsQuery`, `SeatLocationQuery`,
 * `ClaimPlaceOptionsQuery`, `BookingPlaceOptionsQuery`, `RowMoveTargetsQuery`)
 * over the token's brand, so the rights, the scope and the refusals are the
 * console's. The controller dispatches and answers a `Data` class.
 */
final class SeatReadApiController
{
    use ResolvesSeatingRows;

    #[Endpoint(summary: 'Seat figures per published plan of an event: places, booked, held, blocked, free, and the claims that need a hand')]
    #[Returns(data: SeatStatsData::class)]
    public function stats(Request $request, string $event, ActionDispatcher $dispatcher, SeatAssignmentReader $window): JsonResponse
    {
        $brandIds = $this->brandIds($request);
        $rows = $dispatcher->query(EventPlanSeatsQuery::class, $brandIds, $event);
        $unplaced = $dispatcher->query(UnplacedClaimsQuery::class, $brandIds, $event);
        $window->window($event, $brandIds);

        return response()->json(['data' => SeatStatsData::ofRows($rows->toBase()->get(), $unplaced->count())->toArray()]);
    }

    #[Endpoint(summary: 'The seat claims of an event that are not placed yet or only partly, with buyer and holder names')]
    #[Returns(data: UnplacedClaimsData::class)]
    public function unplaced(Request $request, string $event, ActionDispatcher $dispatcher, SeatAssignmentReader $reader): JsonResponse
    {
        $brandIds = $this->brandIds($request);
        $claims = $dispatcher->query(UnplacedClaimsQuery::class, $brandIds, $event)->get();
        $reader->window($event, $brandIds);

        $figures = $reader->unplacedFigures($claims, $brandIds);

        return response()->json(['data' => UnplacedClaimsData::ofClaims($claims, $figures)->toArray()]);
    }

    #[Endpoint(summary: 'The places that belong to some tickets (admissions[]) and some people (users[]) at an event', query: ['admissions' => 'string[]', 'users' => 'string[]'], errors: ['validation_failed'])]
    #[Returns(data: SeatLocationData::class)]
    public function locate(Request $request, string $event, ActionDispatcher $dispatcher, SeatAssignmentReader $window, SeatLocationReader $reader): JsonResponse
    {
        $brandIds = $this->brandIds($request);
        $bookings = $dispatcher->query(SeatLocationQuery::class, $brandIds, $event);
        $eventWindow = $window->window($event, $brandIds);
        $asked = SeatLocationRequestData::validateAndCreate($request->query());

        return response()->json(['data' => (new SeatLocationData(
            admissions: $reader->ofAdmissions($bookings, $eventWindow->brand_id, $event, $asked->admissions),
            users: $reader->ofUsers($bookings, $eventWindow->brand_id, $event, $asked->users),
        ))->toArray()]);
    }

    #[Endpoint(summary: 'The free places a seat claim may be placed on, and the ones it holds now')]
    #[Returns(data: ClaimPlaceOptionsData::class)]
    public function claimOptions(Request $request, string $claim, ActionDispatcher $dispatcher, SeatAssignmentReader $reader): JsonResponse
    {
        $model = $this->claim($dispatcher, $request, $claim);

        return response()->json(['data' => $reader->claimOptions($model, $dispatcher->query(ClaimPlaceOptionsQuery::class, $model))->toArray()]);
    }

    #[Endpoint(summary: 'The places one booked seat may move to')]
    #[Returns(data: BookingPlaceOptionsData::class)]
    public function bookingOptions(Request $request, string $booking, ActionDispatcher $dispatcher, SeatAssignmentReader $reader): JsonResponse
    {
        $model = $this->booking($dispatcher, $request, $booking);

        return response()->json(['data' => $reader->bookingOptions($dispatcher->query(BookingPlaceOptionsQuery::class, $model))->toArray()]);
    }

    #[Endpoint(summary: 'The empty rows a row ticket may be moved to')]
    #[Returns(data: RowTargetsData::class)]
    public function rowTargets(Request $request, string $claim, ActionDispatcher $dispatcher, RowTicketsReader $reader): JsonResponse
    {
        $model = $this->claim($dispatcher, $request, $claim);

        return response()->json(['data' => (new RowTargetsData($reader->targetsOf($model, $dispatcher->query(RowMoveTargetsQuery::class, $model)->get())))->toArray()]);
    }
}
