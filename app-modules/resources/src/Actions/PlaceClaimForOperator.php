<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\SeatAssignedByOperator;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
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
 * Mixing both shapes in one submission is refused. Nothing is mailed; the
 * audit event is dispatched after the outermost commit.
 */
final class PlaceClaimForOperator
{
    public function __construct(
        private readonly AssignPlaceToAdmission $assignToAdmission,
        private readonly AssignPlacesToRegistration $assignToRegistration,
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

        if ($bound !== [] && count($bound) !== count($rows)) {
            throw $this->refuse(__('Either every seat names a ticket or none does.'));
        }

        if (count(array_unique($bound)) !== count($bound)) {
            throw $this->refuse(__('A ticket can have only one seat.'));
        }

        DB::transaction(function () use ($claim, $rows, $bound, $actorUserId): void {
            if ($bound !== []) {
                $this->placeTickets($claim, $rows, $actorUserId);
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
            );
            DB::afterCommit(static fn () => event($event));
        });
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
