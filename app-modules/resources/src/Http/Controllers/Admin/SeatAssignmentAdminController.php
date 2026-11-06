<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\ReleaseSeatForOperator;
use Konventix\Resources\Actions\TransferResourceBooking;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Queries\BookingPlaceOptionsQuery;
use Konventix\Resources\Queries\ClaimPlaceOptionsQuery;
use Konventix\Resources\Queries\PendingRowTicketsQuery;
use Konventix\Resources\Queries\RowClaimsAdminQuery;
use Konventix\Resources\Queries\SeatBookingsAdminQuery;
use Konventix\Resources\Queries\SeatClaimsAdminQuery;
use Konventix\Resources\Queries\UnpickedRowHoldersQuery;
use Konventix\Resources\Queries\UnplacedClaimsQuery;
use Konventix\Resources\Support\RowTicketListsReader;
use Konventix\Resources\Support\RowTicketsReader;
use Konventix\Resources\Support\SeatAssignmentReader;

/**
 * Operator console: claims that need an orga's hand and the placement of
 * one of them (#279). The page lists unplaced and partially placed claims
 * of one event; the dialog behind its row action reads `options` and posts
 * `place`. Every claim and booking is found through its Query
 * (`view-resources`, console scope: a stranger's claim reads as 404) and
 * every write is dispatched (ADR-0015); the lookups around a proven row come
 * from `SeatAssignmentReader`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class SeatAssignmentAdminController
{
    private const string VIEW_REGISTRATIONS = 'registration.view-registrations';

    /** Commerce's capabilities, named as strings: this module imports nothing of it (ADR-0004). */
    private const string VIEW_ORDERS = 'commerce.view-orders';

    private const string BOOK_PAYMENT = 'commerce.book-manual-payment';

    public function index(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, SeatAssignmentReader $reader, RowTicketListsReader $lists, RowTicketsReader $rowTickets): Response
    {
        // The Query first: no `view-resources` is a 403 before the event lookup.
        $claims = $dispatcher->query(UnplacedClaimsQuery::class, $scope->brandIds(), $event)->get();
        $rowClaims = $dispatcher->query(RowClaimsAdminQuery::class, $scope->brandIds(), $event)->get();

        $window = $reader->window($event, $scope->brandIds());
        $figures = $reader->unplacedFigures($claims, $scope->brandIds());
        $names = $figures['names'];
        $typeNames = $figures['typeNames'];
        $held = $figures['held'];
        $admissions = $figures['admissions'];

        $actor = Actor::fromPrincipal($request->user() ?? abort(403));

        // The person column links to the registration only for a viewer who
        // may open it (as the plan inspector decides).
        $mayOpenRegistrations = $actor->can(self::VIEW_REGISTRATIONS);
        $registrationUrl = $mayOpenRegistrations ? static fn (string $registrationId): string => route('admin.registrations.show', $registrationId, absolute: false) : null;

        // The row tickets' two lists (#614): who has no seat yet, and which
        // rows wait for an approval or a payment. They link the existing hand
        // cancellation lists of Commerce only for a viewer who may open them.
        $brandIds = $scope->brandIds();
        $unpicked = $lists->unpicked($dispatcher->query(UnpickedRowHoldersQuery::class, $brandIds, $event)->get(), $brandIds, $registrationUrl);
        $pending = $lists->pending(
            $dispatcher->query(PendingRowTicketsQuery::class, $brandIds, $event)->get(),
            $brandIds,
            $registrationUrl,
            $actor->can(self::VIEW_ORDERS)
                ? static fn (ResourceClaim $claim): string => route('admin.orders.index', ['view' => 'awaiting-settlement', 'provider' => 'bank_transfer', 'event' => $claim->event_id], absolute: false)
                : null,
            $actor->can(self::BOOK_PAYMENT)
                ? static fn (ResourceClaim $claim): string => route('admin.events.pos.index', $claim->event_id, absolute: false)
                : null,
        );

        return Inertia::render('admin/seating/Unplaced', [
            'event' => ['id' => $window->event_id, 'name' => $window->name],
            'claims' => $claims->map(fn (ResourceClaim $claim): array => [
                'id' => $claim->id,
                'registrationId' => $claim->registration_id,
                'registrationUrl' => $mayOpenRegistrations ? route('admin.registrations.show', $claim->registration_id) : null,
                'registrantName' => $claim->registrant_user_id === null
                    ? null
                    : ($names[$claim->registrant_user_id]['name'] ?? substr($claim->registrant_user_id, -8)),
                'quantity' => $claim->quantity,
                'seatingMode' => $claim->seating_mode->value,
                'categoryNames' => collect($claim->resource_type_ids)
                    ->map(fn (string $id): string => (string) ($typeNames[$id] ?? substr($id, -8)))
                    ->values()->all(),
                'createdAt' => $claim->created_at?->toIso8601String(),
                'partial' => $claim->state === ClaimState::Placed && (int) ($held[$claim->id] ?? 0) < $claim->quantity,
                // A row ticket is moved to a row, never seated place by place (ADR-0090).
                'isRowTicket' => $claim->isRowClaim(),
                'admissions' => $admissions[$claim->id]
                    ->map(fn (ResourceAdmission $admission): array => [
                        'id' => $admission->id,
                        'holderName' => $admission->holder_user_id === null
                            ? null
                            : ($names[$admission->holder_user_id]['name'] ?? substr($admission->holder_user_id, -8)),
                    ])->values()->all(),
            ])->values()->all(),
            // The Row tickets tab (ADR-0090, design §7.4, #613).
            'rowTickets' => $rowTickets->tickets($rowClaims, $scope->brandIds(), $mayOpenRegistrations),
            'canPlace' => $actor->can(PlaceClaimForOperator::capability()),
            'canRelease' => $actor->can(ReleaseSeatForOperator::capability()),
            'unpickedRowHolders' => $unpicked,
            'pendingRowTickets' => $pending,
        ]);
    }

    /**
     * The places the dialog may offer: eligible and free, plus the claim's
     * own current places (the pick path replaces all of a claim's bookings,
     * so the dialog must submit those too). Reading them takes
     * `book-on-behalf`, like placing.
     */
    public function options(string $claim, ActionDispatcher $dispatcher, ConsoleScope $scope, SeatAssignmentReader $reader): JsonResponse
    {
        $model = $this->findClaim($dispatcher, $scope, $claim);

        // `book-on-behalf`, asked by the Query that finds the places (403 without it).
        return response()->json($reader->claimOptions($model, $dispatcher->query(ClaimPlaceOptionsQuery::class, $model)));
    }

    /**
     * The places the card's "Umsetzen" may offer for one seat: eligible and
     * free for its claim, never the seat's own place (it is occupied by it).
     */
    public function bookingOptions(string $booking, ActionDispatcher $dispatcher, ConsoleScope $scope, SeatAssignmentReader $reader): JsonResponse
    {
        $model = $this->findBooking($dispatcher, $scope, $booking);

        return response()->json($reader->bookingOptions($dispatcher->query(BookingPlaceOptionsQuery::class, $model)));
    }

    public function transfer(Request $request, string $booking, ActionDispatcher $dispatcher, ConsoleScope $scope, SeatAssignmentReader $reader): RedirectResponse
    {
        $model = $this->findBooking($dispatcher, $scope, $booking);
        $placeId = $request->validate(['placeId' => ['required', 'string']])['placeId'];

        // The target is looked up inside the booking's brand: a place of a
        // stranger's plan reads as a refusal, not as a seat to move onto.
        $target = $reader->transferTarget($model, $placeId);

        if ($target === null) {
            throw ValidationException::withMessages(['placeIds' => __('The chosen place does not exist.')]);
        }

        $dispatcher->dispatch(TransferResourceBooking::class, $model, $target, (string) $request->user()->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Seat moved.')]);

        return back();
    }

    public function release(Request $request, string $booking, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(ReleaseSeatForOperator::class, $this->findBooking($dispatcher, $scope, $booking), (string) $request->user()->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Seat released.')]);

        return back();
    }

    public function place(Request $request, string $claim, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findClaim($dispatcher, $scope, $claim);
        $data = OperatorPlacementData::validateAndCreate($request->all());

        $dispatcher->dispatch(PlaceClaimForOperator::class, $model, $data, (string) $request->user()->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => $data->assignments === [] ? __('Seat released.') : __('Place assigned.')]);

        return back();
    }

    /** 404 for a claim outside the console scope; 403 without `view-resources`. */
    private function findClaim(ActionDispatcher $dispatcher, ConsoleScope $scope, string $claim): ResourceClaim
    {
        /** @var ResourceClaim */
        return $dispatcher->query(SeatClaimsAdminQuery::class, $scope->brandIds())->findOrFail($claim);
    }

    /** 404 for a booking outside the console scope; 403 without `view-resources`. */
    private function findBooking(ActionDispatcher $dispatcher, ConsoleScope $scope, string $booking): ResourceBooking
    {
        /** @var ResourceBooking */
        return $dispatcher->query(SeatBookingsAdminQuery::class, $scope->brandIds())->findOrFail($booking);
    }
}
