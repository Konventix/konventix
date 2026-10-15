<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\SeatAssignedByOperator;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Queries\EligiblePlaces;
use Konventix\Resources\Support\OnBehalfCapability;

/**
 * The orga seats a registration (#279). Two shapes, decided by the rows:
 *
 * - ticket-level (every row names an admission): `AssignPlaceToAdmission`
 *   per row inside one outer transaction, so a refused later row rolls the
 *   earlier ones back;
 * - registration-level (no row names one): `AssignPlacesToRegistration`
 *   with the full submitted set. That Action replaces ALL of the claim's
 *   bookings, so a caller changing one seat of a group submits the seats
 *   it keeps too; a place the claim already holds is released and
 *   re-taken inside the same transaction.
 *
 * - mixed (some rows name an admission, "+1" extra seats do not): the
 *   ticket rows as above, then the unbound rows by hand. `AssignPlacesToRegistration`
 *   would release the just-bound bookings, so the unbound bookings the
 *   claim holds and the submission drops are released, and unbound places
 *   it does not hold yet are held and confirmed.
 *
 * Nothing is mailed; the audit event is dispatched after the outermost commit.
 */
final class PlaceClaimForOperator
{
    public const string REASON_REPLACED = 'operator_replaced';

    public function __construct(
        private readonly AssignPlaceToAdmission $assignToAdmission,
        private readonly AssignPlacesToRegistration $assignToRegistration,
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly ReleaseResourceBooking $release,
        private readonly EligiblePlaces $eligiblePlaces,
        private readonly OnBehalfCapability $capability,
    ) {}

    /**
     * @throws ValidationException keyed `placeIds`
     * @throws AuthorizationException
     */
    public function handle(ResourceClaim $claim, OperatorPlacementData $data, string $actorUserId): void
    {
        if (! $this->capability->holds($claim->brand_id, $actorUserId, Permission::BookOnBehalf)) {
            throw new AuthorizationException(sprintf('Placing on behalf of a registration needs %s.', Permission::BookOnBehalf->value));
        }

        $rows = $data->assignments;

        if ($rows === [] || count($rows) > $claim->quantity) {
            throw $this->refuse(__('This registration has :count seats; the placement names :rows.', ['count' => $claim->quantity, 'rows' => count($rows)]));
        }

        $admissionIds = array_map(static fn (array $row): ?string => $row['admissionId'] ?? null, $rows);
        $bound = array_filter($admissionIds, static fn (?string $id): bool => $id !== null);

        if (count(array_unique($bound)) !== count($bound)) {
            throw $this->refuse(__('A ticket can have only one seat.'));
        }

        $firstId = (string) $rows[0]['placeId'];
        $first = BookableResource::withoutBrandScope()->withTrashed()->find($firstId);
        $ref = $first === null ? $firstId : (string) ($first->ref ?? $first->label);

        try {
            DB::transaction(function () use ($claim, $rows, $bound, $actorUserId, &$previousRefs): void {
                // Claim first: the order the pick Actions lock in.
                $claim = ResourceClaim::withoutBrandScope()->whereKey($claim->getKey())->lockForUpdate()->firstOrFail();
                $previousRefs = $this->refsHeld($claim);

                if ($bound !== []) {
                    $this->releaseDroppedUnbound($claim, $rows);
                    $this->placeTickets($claim, array_values(array_filter($rows, static fn (array $row): bool => ($row['admissionId'] ?? null) !== null)), $actorUserId);
                    $this->placeUnbound($claim, array_values(array_filter($rows, static fn (array $row): bool => ($row['admissionId'] ?? null) === null)));
                } else {
                    $this->assignToRegistration->handle(
                        $claim,
                        array_map(static fn (array $row): string => $row['placeId'], $rows),
                        AssignPlacesToRegistration::ACTOR_OPERATOR,
                        $actorUserId,
                    );
                }

                $claim->refresh();
                $claim->forceFill(['operator_changed_at' => now()])->save();

                $event = new SeatAssignedByOperator(
                    brandId: $claim->brand_id,
                    eventId: $claim->event_id,
                    registrationId: $claim->registration_id,
                    claimId: $claim->id,
                    refs: $this->refsHeld($claim),
                    actorUserId: $actorUserId,
                    previousRefs: $previousRefs,
                );
                DB::afterCommit(static fn () => event($event));
            });
        } catch (DeadlockException) {
            throw $this->changing($ref);
        } catch (QueryException $exception) {
            if (AssignPlacesToRegistration::isRaceFailure($exception)) {
                throw $this->changing($ref);
            }

            throw $exception;
        }
    }

    /**
     * @param  list<array{admissionId: ?string, placeId: string}>  $rows
     */
    private function placeTickets(ResourceClaim $claim, array $rows, string $actorUserId): void
    {
        foreach ($rows as $row) {
            $admission = ResourceAdmission::withoutBrandScope()
                ->whereKey($row['admissionId'])
                ->where('registration_id', $claim->registration_id)
                ->first();

            if ($admission === null || $admission->isRevoked()) {
                throw $this->refuse(__('This ticket cannot be seated on this registration.'));
            }

            $this->assignToAdmission->handle($claim, $admission, $row['placeId'], AssignPlaceToAdmission::ACTOR_OPERATOR, $actorUserId);
        }
    }

    /**
     * Unbound occupying bookings of the claim on a place no row submits
     * (a place submitted on a ticket row is rebound by the ticket Action).
     *
     * @param  list<array{admissionId: ?string, placeId: string}>  $rows
     */
    private function releaseDroppedUnbound(ResourceClaim $claim, array $rows): void
    {
        $submitted = array_map(static fn (array $row): string => $row['placeId'], $rows);

        $dropped = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereNull('admission_id')
            ->whereIn('state', BookingState::occupyingValues())
            ->whereNotIn('resource_id', $submitted)
            ->lockForUpdate()
            ->get();

        foreach ($dropped as $booking) {
            $this->release->handle($booking, BookingState::Released, self::REASON_REPLACED);
        }
    }

    /**
     * @param  list<array{admissionId: ?string, placeId: string}>  $rows
     */
    private function placeUnbound(ResourceClaim $claim, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $window = ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id)
            ?? throw $this->refuse(__('The event window is not projected yet; please try again later.'));

        foreach ($rows as $row) {
            $placeId = $row['placeId'];

            $held = ResourceBooking::withoutBrandScope()
                ->where('claim_id', $claim->id)
                ->where('resource_id', $placeId)
                ->whereIn('state', BookingState::occupyingValues())
                ->exists();

            if ($held) {
                continue;
            }

            $place = $this->eligiblePlaces->forClaim($claim, [$placeId])->first();
            $ref = $place === null ? $placeId : (string) ($place->ref ?? $place->label);

            if ($place === null) {
                throw $this->refuse(__('Place :ref is not available for this registration.', ['ref' => $ref]));
            }

            $occupied = ResourceBooking::withoutBrandScope()
                ->where('resource_id', $placeId)
                ->whereIn('state', BookingState::occupyingValues())
                ->exists();

            if ($occupied) {
                throw $this->refuse(__('Place :ref is already taken.', ['ref' => $ref]));
            }

            $total = ResourceBooking::withoutBrandScope()
                ->where('claim_id', $claim->id)
                ->whereIn('state', BookingState::occupyingValues())
                ->count();

            if ($total >= $claim->quantity) {
                throw $this->refuse(__('This registration has :count seats; the placement names :rows.', ['count' => $claim->quantity, 'rows' => $total + 1]));
            }

            try {
                $this->confirm->handle($this->hold->handle(
                    resource: $place,
                    holderType: ResourceBooking::HOLDER_REGISTRATION,
                    holderId: $claim->registration_id,
                    startsAt: $window->starts_at,
                    endsAt: $window->ends_at,
                    quantity: 1,
                    registrationId: $claim->registration_id,
                    claimId: $claim->id,
                    admissionId: null,
                ));
            } catch (ResourceUnavailableException|DeadlockException) {
                throw $this->taken($ref);
            } catch (QueryException $exception) {
                if (AssignPlacesToRegistration::isRaceFailure($exception)) {
                    throw $this->taken($ref);
                }

                throw $exception;
            }
        }

        $claim->forceFill(['state' => ClaimState::Placed])->save();
    }

    private function changing(string $ref): ValidationException
    {
        return $this->refuse(__('The seat on place :ref is being changed by someone else; please try again.', ['ref' => $ref]));
    }

    private function taken(string $ref): ValidationException
    {
        return $this->refuse(__('Place :ref has just been taken by someone else.', ['ref' => $ref]));
    }

    /**
     * @return list<string>
     */
    private function refsHeld(ResourceClaim $claim): array
    {
        $resourceIds = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('resource_id');

        $refs = [];

        foreach (BookableResource::withoutBrandScope()->withTrashed()->whereIn('id', $resourceIds)->get() as $place) {
            $refs[] = (string) ($place->ref ?? $place->label);
        }

        sort($refs);

        return $refs;
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['placeIds' => $message]);
    }
}
