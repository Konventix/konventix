<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AfterSettlement;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Seating\RowHoldRequest;
use Konventix\Platform\Seating\RowHoldResult;
use Konventix\Resources\Actions\Concerns\TakesSeatRows;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\RowAwaiting;
use Konventix\Resources\Enums\SeatingMode;
use Konventix\Resources\Events\RowHoldRecorded;
use Konventix\Resources\Events\SeatClaimCreated;
use Konventix\Resources\Events\SeatClaimPlaced;
use Konventix\Resources\Exceptions\NoFittingRowException;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Support\FittingSeatRows;
use Throwable;

/**
 * The checkout's row hold (ADR-0090 point 4, design §6.2): a row ticket's
 * submission takes the smallest fitting completely empty row, every place of
 * it, inside the submission's own transaction — the one place a seat is held
 * before confirmation. Nobody picks here: Resources chooses the row, and the
 * buyer's switch and the holders' seats come after confirmation (§7).
 *
 * In the caller's transaction, as a savepoint of its own:
 *
 * 1. the **row claim** is created now, before confirmation — `pick` mode,
 *    the grant's categories and size range — so the later
 *    `CreateSeatClaims` on `RegistrationConfirmed` finds it (unique
 *    `(registration_id, amendment_id)`);
 * 2. the row is taken (`TakesSeatRows`: first fit, `SKIP LOCKED`, re-check,
 *    every place in ascending id order in a savepoint, at most five rows);
 * 3. the claim is `placed`, names the row and holds its seat count as
 *    `quantity` — the quota units the registration now consumes.
 *
 * The places are held with `resources.row_hold_minutes` on the clock when
 * the request runs on one (an `instant` type without approval waiting for
 * its payment), without a clock otherwise (approval, invoice): the sweep
 * never sees those. No row: the savepoint rolls the claim back and the
 * answer is null — nothing written. A deadlock is not caught (see
 * `TakesSeatRows`); it is recorded for after the rollback and rethrown.
 *
 * `$onlySeatRowId` narrows the candidates to one row — the race probe's
 * handle (`resources:probe-seat-race --row`), never a buyer's choice.
 *
 * ADR-0015 step 3 (R7): an inner, system-only Action, dispatched by
 * `Seating\ResourcesRowSeating` as `resources:row-hold`.
 */
final class HoldRowForRegistration implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;
    use TakesSeatRows;

    public function __construct(
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly FittingSeatRows $rows,
    ) {}

    public function handle(RowHoldRequest $request, ?string $onlySeatRowId = null): ?RowHoldResult
    {
        $window = ResourceEventWindow::forEvent($request->brandId, $request->eventId);

        if ($window === null || $request->resourceTypeIds === [] || $request->minSeats > $request->maxSeats) {
            $this->recordNoneFree($request);

            return null;
        }

        try {
            return DB::transaction(fn (): RowHoldResult => $this->hold($request, $window, $onlySeatRowId));
        } catch (NoFittingRowException) {
            $this->recordNoneFree($request);

            return null;
        } catch (Throwable $exception) {
            if (self::isConcurrencyFailure($exception)) {
                $this->recordDeadlock($request->brandId, $request->eventId, $request->registrationId);
            }

            throw $exception;
        }
    }

    private function hold(RowHoldRequest $request, ResourceEventWindow $window, ?string $onlySeatRowId): RowHoldResult
    {
        $claim = new ResourceClaim([
            'event_id' => $request->eventId,
            'registration_id' => $request->registrationId,
            'registrant_user_id' => $request->registrantUserId,
            'amendment_id' => null,
            'resource_type_ids' => $request->resourceTypeIds,
            'seating_mode' => SeatingMode::Pick,
            'quantity' => $request->minSeats,
            'state' => ClaimState::Unplaced,
            'row_seats_min' => $request->minSeats,
            'row_seats_max' => $request->maxSeats,
        ]);
        // brand_id from the request, not ambient context (ADR-0010). What the
        // row waits for, if anything, is the organiser's pending list (#614).
        $claim->forceFill([
            'brand_id' => $request->brandId,
            ...$this->awaitingOf($request),
        ])->save();

        $holdMinutes = $request->runsOnClock() ? max(1, (int) config('resources.row_hold_minutes', 30)) : 0;
        $taken = $this->takeRow($claim, $window, $holdMinutes, confirm: false, onlySeatRowId: $onlySeatRowId);

        if ($taken === null) {
            throw new NoFittingRowException(sprintf('No fitting empty row for registration [%s].', $request->registrationId));
        }

        $row = $taken['row'];
        $claim->forceFill([
            'state' => ClaimState::Placed,
            'seat_row_id' => $row->id,
            'quantity' => $row->seat_count,
        ])->save();

        AfterCommit::dispatch(new SeatClaimCreated(
            claimId: $claim->id,
            registrationId: $claim->registration_id,
            eventId: $claim->event_id,
            brandId: $claim->brand_id,
        ));
        AfterCommit::dispatch(new SeatClaimPlaced(
            claimId: $claim->id,
            registrationId: $claim->registration_id,
            eventId: $claim->event_id,
            brandId: $claim->brand_id,
            placeIds: array_map(static fn (ResourceBooking $booking): string => $booking->resource_id, $taken['bookings']),
        ));
        $this->recordRowHold($claim, RowHoldRecorded::HELD, $row->id);

        return new RowHoldResult(
            claimId: $claim->id,
            seatRowId: $row->id,
            label: $row->label,
            seatCount: $row->seat_count,
            holdExpiresAt: $taken['bookings'][0]->hold_expires_at?->toIso8601String(),
        );
    }

    /**
     * Why the row will wait for its registration, as far as the request says
     * (#614, design §8): an application waits for an organiser (`approval`);
     * a hold with neither a clock nor an approval is an invoice type's, which
     * waits for its payment (a free type confirms in this very transaction and
     * `RegistrationConfirmed` clears it again). A clocked hold is an ordinary
     * cart checkout, which its clock and the cart end by themselves — nothing
     * to list.
     *
     * @return array{awaiting?: RowAwaiting, awaiting_since?: CarbonImmutable}
     */
    private function awaitingOf(RowHoldRequest $request): array
    {
        if ($request->awaitingApproval) {
            return ['awaiting' => RowAwaiting::Approval, 'awaiting_since' => now()->toImmutable()];
        }

        if (! $request->clocked) {
            return ['awaiting' => RowAwaiting::Invoice, 'awaiting_since' => now()->toImmutable()];
        }

        return [];
    }

    private function recordNoneFree(RowHoldRequest $request): void
    {
        AfterSettlement::dispatch(new RowHoldRecorded(
            brandId: $request->brandId,
            eventId: $request->eventId,
            registrationId: $request->registrationId,
            outcome: RowHoldRecorded::NONE_FREE,
        ));
    }
}
