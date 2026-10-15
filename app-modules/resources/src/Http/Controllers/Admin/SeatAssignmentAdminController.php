<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\ReleaseSeatForOperator;
use Konventix\Resources\Actions\TransferResourceBooking;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\EligiblePlaces;
use Konventix\Resources\Queries\UnplacedClaimsQuery;
use Konventix\Resources\Support\PlanZoneLabels;

/**
 * Operator console: claims that need an orga's hand and the placement of
 * one of them (#279). The page lists unplaced and partially placed claims
 * of one event; the dialog behind its row action reads `options` and posts
 * `place`. Every method opens with its Gate, then lifts the brand scope and
 * bounds the claim by the console scope (a stranger's claim reads as 404).
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class SeatAssignmentAdminController
{
    public function index(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $directory): Response
    {
        Gate::authorize(Permission::ViewResources->value);

        $window = ResourceEventWindow::withoutBrandScope()
            ->whereIn('brand_id', $scope->brandIds())
            ->where('event_id', $event)
            ->firstOrFail();

        $claims = $dispatcher->query(UnplacedClaimsQuery::class, $scope->brandIds(), $event)->get();

        $admissions = ResourceAdmission::withoutBrandScope()
            ->whereIn('registration_id', $claims->pluck('registration_id')->all())
            ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
            ->orderBy('id')
            ->get()
            ->groupBy('registration_id');

        $names = $directory->namesFor(
            array_values(array_unique(array_filter(array_merge(
                $claims->pluck('registrant_user_id')->all(),
                $admissions->flatten()->pluck('holder_user_id')->all(),
            )))),
            $scope->brandIds(),
        );

        $typeNames = ResourceType::withoutBrandScope()
            ->whereIn('id', $claims->pluck('resource_type_ids')->flatten()->unique()->all())
            ->pluck('name', 'id');

        $held = ResourceBooking::withoutBrandScope()
            ->whereIn('claim_id', $claims->pluck('id')->all())
            ->whereIn('state', BookingState::occupyingValues())
            ->selectRaw('claim_id, count(*) as held')
            ->groupBy('claim_id')
            ->pluck('held', 'claim_id');

        return Inertia::render('admin/seating/Unplaced', [
            'event' => ['id' => $window->event_id, 'name' => $window->name],
            'claims' => $claims->map(fn (ResourceClaim $claim): array => [
                'id' => $claim->id,
                'registrationId' => $claim->registration_id,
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
                'admissions' => ($admissions[$claim->registration_id] ?? collect())
                    ->map(fn (ResourceAdmission $admission): array => [
                        'id' => $admission->id,
                        'holderName' => $admission->holder_user_id === null
                            ? null
                            : ($names[$admission->holder_user_id]['name'] ?? substr($admission->holder_user_id, -8)),
                    ])->values()->all(),
            ])->values()->all(),
            'canPlace' => Gate::allows(Permission::BookOnBehalf->value),
        ]);
    }

    /**
     * The places the dialog may offer: eligible and free, plus the claim's
     * own current places (the pick path replaces all of a claim's bookings,
     * so the dialog must submit those too).
     */
    public function options(string $claim, ConsoleScope $scope, EligiblePlaces $eligible): JsonResponse
    {
        Gate::authorize(Permission::BookOnBehalf->value);

        $model = $this->find($claim, $scope);
        $free = $this->freePlacesFor($model, $eligible);

        $current = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $model->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->get(['resource_id', 'admission_id']);

        $currentPlaces = BookableResource::withoutBrandScope()->withTrashed()
            ->whereIn('id', $current->pluck('resource_id')->all())
            ->get()
            ->keyBy('id');

        $shown = $free->concat($currentPlaces);
        $zones = PlanZoneLabels::forPlans(array_values(array_unique(array_filter($shown->pluck('plan_id')->all()))));
        $typeNames = ResourceType::withoutBrandScope()
            ->whereIn('id', $shown->pluck('resource_type_id')->unique()->all())
            ->pluck('name', 'id');

        return response()->json([
            'places' => $free->values()->map(fn (BookableResource $place): array => [
                'id' => $place->id,
                'ref' => (string) ($place->ref ?? $place->label),
                'label' => $place->label,
                'zone' => $place->zone_id === null ? null : ($zones[$place->plan_id][$place->zone_id] ?? null),
                'category' => (string) ($typeNames[$place->resource_type_id] ?? ''),
            ])->all(),
            'current' => $current->map(function (ResourceBooking $booking) use ($currentPlaces, $zones, $typeNames): array {
                $place = $currentPlaces->get($booking->resource_id);

                return [
                    'placeId' => $booking->resource_id,
                    'ref' => $place === null ? '' : (string) ($place->ref ?? $place->label),
                    'zone' => $place?->zone_id === null ? null : ($zones[$place->plan_id][$place->zone_id] ?? null),
                    'category' => $place === null ? '' : (string) ($typeNames[$place->resource_type_id] ?? ''),
                    'admissionId' => $booking->admission_id,
                ];
            })->values()->all(),
        ]);
    }

    /**
     * The places the card's "Umsetzen" may offer for one seat: eligible and
     * free for its claim, never the seat's own place (it is occupied by it).
     */
    public function bookingOptions(string $booking, ConsoleScope $scope, EligiblePlaces $eligible): JsonResponse
    {
        Gate::authorize(Permission::BookOnBehalf->value);

        $model = $this->findBooking($booking, $scope);
        $claim = ResourceClaim::withoutBrandScope()->find($model->claim_id);

        if ($claim === null) {
            return response()->json(['places' => []]);
        }

        $free = $this->freePlacesFor($claim, $eligible)
            ->reject(fn (BookableResource $place): bool => $place->id === $model->resource_id);
        $zones = PlanZoneLabels::forPlans(array_values(array_unique(array_filter($free->pluck('plan_id')->all()))));
        $typeNames = ResourceType::withoutBrandScope()
            ->whereIn('id', $free->pluck('resource_type_id')->unique()->all())
            ->pluck('name', 'id');

        return response()->json([
            'places' => $free->values()->map(fn (BookableResource $place): array => [
                'id' => $place->id,
                'ref' => (string) ($place->ref ?? $place->label),
                'label' => $place->label,
                'zone' => $place->zone_id === null ? null : ($zones[$place->plan_id][$place->zone_id] ?? null),
                'category' => (string) ($typeNames[$place->resource_type_id] ?? ''),
            ])->all(),
        ]);
    }

    public function transfer(Request $request, string $booking, ConsoleScope $scope, TransferResourceBooking $transfer): RedirectResponse
    {
        Gate::authorize(Permission::BookOnBehalf->value);

        $model = $this->findBooking($booking, $scope);
        $placeId = $request->validate(['placeId' => ['required', 'string']])['placeId'];

        // The target is looked up inside the booking's brand: a place of a
        // stranger's plan reads as a refusal, not as a seat to move onto.
        $target = BookableResource::withoutBrandScope()
            ->where('brand_id', $model->brand_id)
            ->whereKey($placeId)
            ->first();

        if ($target === null) {
            throw ValidationException::withMessages(['placeIds' => __('The chosen place does not exist.')]);
        }

        $transfer->handle($model, $target, (string) $request->user()->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Seat moved.')]);

        return back();
    }

    public function release(Request $request, string $booking, ConsoleScope $scope, ReleaseSeatForOperator $release): RedirectResponse
    {
        Gate::authorize(Permission::ReleaseBookings->value);

        $release->handle($this->findBooking($booking, $scope), (string) $request->user()->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Seat released.')]);

        return back();
    }

    public function place(Request $request, string $claim, ConsoleScope $scope, PlaceClaimForOperator $placeClaim): RedirectResponse
    {
        Gate::authorize(Permission::BookOnBehalf->value);

        $model = $this->find($claim, $scope);
        $data = OperatorPlacementData::validateAndCreate($request->all());

        $placeClaim->handle($model, $data, (string) $request->user()->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Place assigned.')]);

        return back();
    }

    /**
     * @return Collection<string, BookableResource>
     */
    private function freePlacesFor(ResourceClaim $claim, EligiblePlaces $eligible): Collection
    {
        $eligiblePlaces = $eligible->forClaim($claim);

        $occupied = ResourceBooking::withoutBrandScope()
            ->whereIn('resource_id', $eligiblePlaces->keys()->all())
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('resource_id')
            ->all();

        return $eligiblePlaces->reject(fn (BookableResource $place): bool => in_array($place->id, $occupied, true));
    }

    private function findBooking(string $booking, ConsoleScope $scope): ResourceBooking
    {
        $model = ResourceBooking::withoutBrandScope()->findOrFail($booking);

        abort_unless($scope->allows($model->brand_id), 404);

        return $model;
    }

    private function find(string $claim, ConsoleScope $scope): ResourceClaim
    {
        $model = ResourceClaim::withoutBrandScope()->findOrFail($claim);

        abort_unless($scope->allows($model->brand_id), 404);

        return $model;
    }
}
