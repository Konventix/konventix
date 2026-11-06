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
use Konventix\Resources\Events\SeatAssignedByOperator;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Support\SeatRace;

/**
 * The organiser swaps two holders of one row ticket (ADR-0090, design §7.4,
 * D-RES-12: swaps between holders stay the organiser's). Both tickets must
 * sit in the row; their two bookings are released and held again crosswise
 * in one transaction — both released first, so the one-place-per-ticket
 * index never sees one ticket on two places, then held in **ascending place
 * id order**, the order every multi-place writer keeps. Nothing else of the
 * row moves.
 *
 * `resources.book-on-behalf` inside the console scope; a holder cannot swap
 * (they move to a free seat of their row, `AssignPlaceToAdmission`).
 * Audited as `SeatAssignedByOperator` after the commit; nothing is mailed.
 */
final class SwapRowSeats implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public const string REASON_SWAPPED = 'row_swapped';

    public function __construct(
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly ReleaseResourceBooking $release,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::BookOnBehalf;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $attributedTo = $arguments[3] ?? $arguments['actorUserId'] ?? null;

        if ($actor->type === ActorType::User && $attributedTo !== null && $attributedTo !== $actor->id) {
            return false;
        }

        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException keyed `admissionIds`
     */
    public function handle(ResourceClaim $claim, string $firstAdmissionId, string $secondAdmissionId, ?string $actorUserId): void
    {
        if ($firstAdmissionId === $secondAdmissionId) {
            throw $this->refuse(__('Choose two different tickets to swap.'));
        }

        try {
            DB::transaction(function () use ($claim, $firstAdmissionId, $secondAdmissionId, $actorUserId): void {
                $locked = ResourceClaim::withoutBrandScope()->whereKey($claim->getKey())->lockForUpdate()->firstOrFail();

                if (! $locked->isRowClaim() || $locked->state !== ClaimState::Placed || $locked->seat_row_id === null) {
                    throw $this->refuse(__('Only the holders of a row ticket with a row can swap seats.'));
                }

                $bookings = ResourceBooking::withoutBrandScope()
                    ->where('claim_id', $locked->id)
                    ->whereIn('admission_id', [$firstAdmissionId, $secondAdmissionId])
                    ->whereIn('state', BookingState::occupyingValues())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('admission_id');

                $first = $bookings->get($firstAdmissionId);
                $second = $bookings->get($secondAdmissionId);

                if ($first === null || $second === null) {
                    throw $this->refuse(__('Both tickets need a seat in the row to swap; seat the other one on a free place instead.'));
                }

                $refs = $this->refsOf($locked);

                // Crosswise: each place goes to the other ticket.
                $assignments = [
                    $first->resource_id => [$second->admission_id, $first],
                    $second->resource_id => [$first->admission_id, $second],
                ];
                ksort($assignments, SORT_STRING);

                $this->release->handle($first, BookingState::Released, self::REASON_SWAPPED);
                $this->release->handle($second, BookingState::Released, self::REASON_SWAPPED);

                foreach ($assignments as $placeId => [$admissionId, $old]) {
                    $place = BookableResource::withoutBrandScope()->findOrFail($placeId);
                    $booking = $this->hold->handle(
                        resource: $place,
                        holderType: ResourceBooking::HOLDER_REGISTRATION,
                        holderId: $locked->registration_id,
                        startsAt: $old->starts_at,
                        endsAt: $old->ends_at,
                        quantity: 1,
                        registrationId: $locked->registration_id,
                        claimId: $locked->id,
                        admissionId: $admissionId,
                        holdMinutes: 0,
                    );

                    if ($old->state === BookingState::Confirmed) {
                        $this->confirm->handle($booking);
                    }
                }

                $locked->forceFill(['operator_changed_at' => now()])->save();

                AfterCommit::dispatch(new SeatAssignedByOperator(
                    brandId: $locked->brand_id,
                    eventId: $locked->event_id,
                    registrationId: $locked->registration_id,
                    claimId: $locked->id,
                    refs: $refs,
                    actorUserId: $actorUserId,
                    previousRefs: $refs,
                ));
            });
        } catch (ResourceUnavailableException|DeadlockException) {
            throw $this->refuse(__('The seats are being changed right now; please try again.'));
        } catch (QueryException $exception) {
            if (SeatRace::isRaceFailure($exception) || str_contains($exception->getMessage(), 'resource_bookings_one_place_per_admission')) {
                throw $this->refuse(__('The seats are being changed right now; please try again.'));
            }

            throw $exception;
        }
    }

    /**
     * @return list<string>
     */
    private function refsOf(ResourceClaim $claim): array
    {
        $refs = array_values(BookableResource::withoutBrandScope()
            ->where('brand_id', $claim->brand_id)
            ->where('seat_row_id', $claim->seat_row_id)
            ->get(['id', 'ref', 'label'])
            ->map(static fn (BookableResource $place): string => (string) ($place->ref ?? $place->label))
            ->all());

        sort($refs, SORT_NATURAL);

        return $refs;
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['admissionIds' => $message]);
    }
}
