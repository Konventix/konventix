<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\SeatReleasedByOperator;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Support\SeatRace;

/**
 * The orga gives one seat of a registration back (#279). Booking and claim
 * are locked, the booking released with reason `operator_released_seat`;
 * the claim goes back to `unplaced` when no occupying booking of it is left.
 *
 * A row ticket's seat is given back to its row, never to the hall (ADR-0090,
 * design §7.2): the holder's booking is re-held unbound (`UnbindRowSeat`), so
 * the holder is unpicked and the row keeps every place. An unpicked seat of a
 * row is refused — the row is moved as a whole, never thinned.
 */
final class ReleaseSeatForOperator implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public const string REASON = 'operator_released_seat';

    public function __construct(
        private readonly ReleaseResourceBooking $release,
        private readonly UnbindRowSeat $unbind,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ReleaseBookings;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        // The person the change is attributed to is the actor (as for the seat picks, R16);
        // a UI flag asks `can()` on the row alone, with no attribution to compare.
        $attributedTo = $arguments[1] ?? $arguments['actorUserId'] ?? null;

        if ($actor->type === ActorType::User && $attributedTo !== null && $attributedTo !== $actor->id) {
            return false;
        }

        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException keyed `placeIds`
     */
    public function handle(ResourceBooking $booking, ?string $actorUserId): void
    {
        if ($booking->claim_id === null) {
            throw $this->refuse(__('This seat is no longer booked.'));
        }

        $ref = (string) ((($place = BookableResource::withoutBrandScope()->withTrashed()->find($booking->resource_id)) !== null) ? ($place->ref ?? $place->label) : $booking->resource_id);

        try {
            DB::transaction(function () use ($booking, $actorUserId): void {
                // Claim first, then the booking: the order the pick Actions
                // lock in, so the two cannot deadlock on each other.
                $claim = ResourceClaim::withoutBrandScope()->whereKey($booking->claim_id)->lockForUpdate()->firstOrFail();
                $locked = ResourceBooking::withoutBrandScope()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();

                if (! in_array($locked->state, [BookingState::Held, BookingState::Confirmed], true) || $locked->claim_id !== $claim->id) {
                    throw $this->refuse(__('This seat is no longer booked.'));
                }

                if ($claim->state === ClaimState::Released) {
                    throw $this->refuse(__('This registration no longer holds a seat claim.'));
                }

                $place = BookableResource::withoutBrandScope()->withTrashed()->findOrFail($locked->resource_id);

                if ($claim->isRowClaim()) {
                    if ($locked->admission_id === null) {
                        throw $this->refuse(__('An unpicked seat belongs to the row; move the whole row instead.'));
                    }

                    $this->unbind->handle($locked, self::REASON);
                    $claim->forceFill(['operator_changed_at' => now()])->save();
                } else {
                    $this->release->handle($locked, BookingState::Released, self::REASON);

                    $remaining = ResourceBooking::withoutBrandScope()
                        ->where('claim_id', $claim->id)
                        ->whereIn('state', BookingState::occupyingValues())
                        ->count();

                    $claim->forceFill([
                        'state' => $remaining > 0 ? ClaimState::Placed : ClaimState::Unplaced,
                        'operator_changed_at' => now(),
                    ])->save();
                }

                $event = new SeatReleasedByOperator(
                    brandId: $claim->brand_id,
                    eventId: $claim->event_id,
                    registrationId: $claim->registration_id,
                    claimId: $claim->id,
                    ref: (string) ($place->ref ?? $place->label),
                    actorUserId: $actorUserId,
                );
                AfterCommit::dispatch($event);
            });
        } catch (DeadlockException) {
            throw $this->refuse(__('The seat on place :ref is being changed by someone else; please try again.', ['ref' => $ref]));
        } catch (QueryException $exception) {
            if (SeatRace::isRaceFailure($exception)) {
                throw $this->refuse(__('The seat on place :ref is being changed by someone else; please try again.', ['ref' => $ref]));
            }

            throw $exception;
        }
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['placeIds' => $message]);
    }
}
