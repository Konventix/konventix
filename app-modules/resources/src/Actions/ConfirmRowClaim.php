<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Resources\Actions\Concerns\TakesSeatRows;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\SeatingMode;
use Konventix\Resources\Events\RowHoldRecorded;
use Konventix\Resources\Events\SeatClaimCreated;
use Konventix\Resources\Events\SeatClaimPlaced;
use Konventix\Resources\Exceptions\RowRetakeRefusedException;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Support\FittingSeatRows;
use Throwable;

/**
 * The payment (or the deferral) confirms a row ticket's row (ADR-0090
 * point 4, design §6.4). Runs from `FulfilClaimsOnRegistrationConfirmed`
 * and `FulfilClaimsOnRegistrationAwaitingDeferredSettlement`, before
 * `CreateSeatClaims`, for the registration's row grant only:
 *
 * - every place of the claim's row still held on its clock, or held without
 *   one → each is confirmed (`ConfirmResourceBooking` clears the clock); all
 *   already confirmed (the deferral came first, ADR-0071 point 4) → nothing;
 * - a place expired or released (a long hosted checkout outlived the clock,
 *   or the sweep ran) → the rest is released and a row is **taken again**:
 *   the same row if it is still empty, else the first fitting empty one, no
 *   clock (`TakesSeatRows`). A different seat count goes through Platform's
 *   `SeatUnitLedger` with the claim id as `changeId`; a refusal rolls the
 *   re-take back;
 * - no row at all (or the refusal) leaves the claim `unplaced`, the
 *   registration standing — paid, or awaiting a transfer — and the case
 *   visible: `confirmed_at` is set either way, so `resource_row_claims_without_row`
 *   counts it, `KonventixRowTicketWithoutRow` fires and the organiser's list
 *   puts it first (R1).
 *
 * A registration that reached confirmation without a row claim (an import,
 * or a brand that switched Resources on since) gets one here, and a row is
 * taken for it the same way.
 *
 * Idempotent: a second confirmation finds the row confirmed and adds
 * nothing. Runs in the caller's transaction (the payment's, the deferral's);
 * the claim is locked first, then its bookings, the order every claim writer
 * keeps.
 *
 * @phpstan-type Grant array{kind: string, role: string, quantity: int, resource_type_id: string|null, resource_type_ids?: list<string>|null, seating_mode?: string|null, row_seats_min?: int|null, row_seats_max?: int|null}
 *
 * ADR-0015 step 3 (R7): an inner, system-only Action, dispatched by the
 * fulfilment listeners as `resources:claim-fulfilment`.
 */
final class ConfirmRowClaim implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;
    use TakesSeatRows;

    public const string REASON_ROW_RETAKEN = 'row_retaken';

    public function __construct(
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly ReleaseResourceBooking $release,
        private readonly FittingSeatRows $rows,
    ) {}

    /**
     * @param  list<Grant>  $grants
     */
    public function handle(string $registrationId, string $eventId, string $brandId, ?string $registrantUserId, array $grants): ?ResourceClaim
    {
        $grant = self::rowGrantOf($grants);

        if ($grant === null) {
            return null;
        }

        try {
            return DB::transaction(fn (): ResourceClaim => $this->confirmRow($registrationId, $eventId, $brandId, $registrantUserId, $grant));
        } catch (Throwable $exception) {
            if (self::isConcurrencyFailure($exception)) {
                $this->recordDeadlock($brandId, $eventId, $registrationId);
            }

            throw $exception;
        }
    }

    /**
     * The registration's row grant: a `seating` grant with both row bounds
     * (#611). A type carries at most one seating grant.
     *
     * @param  list<Grant>  $grants
     * @return array{resource_type_ids: list<string>, row_seats_min: int, row_seats_max: int}|null
     */
    public static function rowGrantOf(array $grants): ?array
    {
        foreach ($grants as $grant) {
            $min = $grant['row_seats_min'] ?? null;
            $max = $grant['row_seats_max'] ?? null;
            $categories = $grant['resource_type_ids'] ?? null;

            if ($grant['kind'] === 'seating' && $min !== null && $max !== null && is_array($categories) && $categories !== []) {
                return ['resource_type_ids' => $categories, 'row_seats_min' => (int) $min, 'row_seats_max' => (int) $max];
            }
        }

        return null;
    }

    /**
     * @param  array{resource_type_ids: list<string>, row_seats_min: int, row_seats_max: int}  $grant
     */
    private function confirmRow(string $registrationId, string $eventId, string $brandId, ?string $registrantUserId, array $grant): ResourceClaim
    {
        $claim = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('registration_id', $registrationId)
            ->whereNull('amendment_id')
            ->lockForUpdate()
            ->first() ?? $this->createClaim($registrationId, $eventId, $brandId, $registrantUserId, $grant);

        if ($claim->state === ClaimState::Released) {
            return $claim;
        }

        /** @var list<ResourceBooking> $bookings */
        $bookings = array_values(ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->all());

        if ($this->intact($claim, $bookings)) {
            $confirmedAny = false;

            foreach ($bookings as $booking) {
                if ($booking->state === BookingState::Held) {
                    $this->confirm->handle($booking);
                    $confirmedAny = true;
                }
            }

            if ($confirmedAny) {
                $this->recordRowHold($claim, RowHoldRecorded::CONFIRMED);
            }

            return $this->markConfirmed($claim);
        }

        foreach ($bookings as $booking) {
            $this->release->handle($booking, BookingState::Released, self::REASON_ROW_RETAKEN);
        }

        $this->retake($claim, $eventId, $brandId);

        return $this->markConfirmed($claim);
    }

    /**
     * Every place of the claim's row still occupied by the claim, none past
     * its clock.
     *
     * @param  list<ResourceBooking>  $bookings
     */
    private function intact(ResourceClaim $claim, array $bookings): bool
    {
        if ($claim->seat_row_id === null || $bookings === [] || count($bookings) !== $claim->quantity) {
            return false;
        }

        foreach ($bookings as $booking) {
            if ($booking->state === BookingState::Held && $booking->isExpired()) {
                return false;
            }
        }

        return true;
    }

    private function retake(ResourceClaim $claim, string $eventId, string $brandId): void
    {
        $window = ResourceEventWindow::forEvent($brandId, $eventId);
        $previousUnits = $claim->seat_row_id !== null ? $claim->quantity : null;

        $taken = null;

        if ($window !== null) {
            try {
                $taken = DB::transaction(function () use ($claim, $window, $previousUnits): ?array {
                    $taken = $this->takeRow($claim, $window, 0, confirm: true, preferredRowId: $claim->seat_row_id);

                    if ($taken !== null && $taken['row']->seat_count !== $previousUnits) {
                        $adjustment = app(SeatUnitLedger::class)->adjust($claim->brand_id, $claim->registration_id, $taken['row']->seat_count, $claim->id);

                        if (! $adjustment->ok) {
                            throw new RowRetakeRefusedException(sprintf('The quota refused %d seats for claim [%s]: %s.', $taken['row']->seat_count, $claim->id, (string) $adjustment->refusal));
                        }
                    }

                    return $taken;
                });
            } catch (RowRetakeRefusedException) {
                $taken = null;
            }
        }

        if ($taken === null) {
            $claim->forceFill(['state' => ClaimState::Unplaced])->save();
            $this->recordRowHold($claim, RowHoldRecorded::NONE_FREE);

            return;
        }

        $row = $taken['row'];
        $claim->forceFill([
            'state' => ClaimState::Placed,
            'seat_row_id' => $row->id,
            'quantity' => $row->seat_count,
        ])->save();

        AfterCommit::dispatch(new SeatClaimPlaced(
            claimId: $claim->id,
            registrationId: $claim->registration_id,
            eventId: $claim->event_id,
            brandId: $claim->brand_id,
            placeIds: array_map(static fn (ResourceBooking $booking): string => $booking->resource_id, $taken['bookings']),
        ));
        $this->recordRowHold($claim, RowHoldRecorded::RETAKEN, $row->id);
    }

    /**
     * @param  array{resource_type_ids: list<string>, row_seats_min: int, row_seats_max: int}  $grant
     */
    private function createClaim(string $registrationId, string $eventId, string $brandId, ?string $registrantUserId, array $grant): ResourceClaim
    {
        $claim = new ResourceClaim([
            'event_id' => $eventId,
            'registration_id' => $registrationId,
            'registrant_user_id' => $registrantUserId,
            'amendment_id' => null,
            'resource_type_ids' => $grant['resource_type_ids'],
            'seating_mode' => SeatingMode::Pick,
            'quantity' => $grant['row_seats_min'],
            'state' => ClaimState::Unplaced,
            'row_seats_min' => $grant['row_seats_min'],
            'row_seats_max' => $grant['row_seats_max'],
        ]);
        $claim->forceFill(['brand_id' => $brandId])->save();

        AfterCommit::dispatch(new SeatClaimCreated(
            claimId: $claim->id,
            registrationId: $registrationId,
            eventId: $eventId,
            brandId: $brandId,
        ));

        return $claim;
    }

    private function markConfirmed(ResourceClaim $claim): ResourceClaim
    {
        if ($claim->confirmed_at === null) {
            $claim->forceFill(['confirmed_at' => now()])->save();
        }

        return $claim;
    }
}
