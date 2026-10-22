<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions\Concerns;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AfterSettlement;
use Konventix\Resources\Events\ResourceBookingRefused;
use Konventix\Resources\Events\RowHoldRecorded;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\SeatRow;
use PDOException;
use Throwable;

/**
 * Takes a whole fitting empty row for a row claim, all of its places or none
 * (ADR-0090 point 5, design §6.2 steps 2–4 and §6.3) — the one way a row
 * claim books, at checkout (`HoldRowForRegistration`) and when a
 * confirmation takes a row again (`ConfirmRowClaim`).
 *
 * Per candidate, in first-fit order (`FittingSeatRows`): the row is locked
 * `FOR UPDATE … SKIP LOCKED` — a row another checkout is taking is skipped,
 * never waited for — and re-checked under the lock; then every place is held
 * in **ascending id order** inside a savepoint. A single ticket that takes a
 * place in the same instant makes one insert fail with `23P01`
 * (`ResourceUnavailableException`): the savepoint rolls the partial row back
 * — an ordinary error, Laravel returns to it — and the next candidate is
 * tried, at most `MAX_ROW_ATTEMPTS` rows. The exclusion constraint stays the
 * only judge.
 *
 * A deadlock (`40P01`) or serialisation failure (`40001`) is **not caught**:
 * Laravel rethrows it through every nesting level as `DeadlockException`
 * without returning to the savepoint, and the transaction is aborted — no
 * statement may follow. The outermost caller answers it (the submission's
 * "please try again", design §6.3); `recordDeadlock()` only books the metric
 * for after the rollback.
 *
 * The using Action provides `$hold` (`HoldResourceBooking`), `$confirm`
 * (`ConfirmResourceBooking`) and `$rows` (`FittingSeatRows`).
 */
trait TakesSeatRows
{
    /** Rows tried per attempt before the answer is "none free right now" (design §6.3). */
    private const int MAX_ROW_ATTEMPTS = 5;

    /**
     * @param  int  $holdMinutes  the hold's clock; 0 holds without one
     * @param  bool  $confirm  confirm each place in the same savepoint (a confirmation taking a row again)
     * @param  string|null  $preferredRowId  tried first, if it still fits (the row a claim held before its clock ran out)
     * @param  string|null  $onlySeatRowId  only this row (the race probe)
     * @return array{row: SeatRow, bookings: list<ResourceBooking>}|null
     */
    private function takeRow(
        ResourceClaim $claim,
        ResourceEventWindow $window,
        int $holdMinutes,
        bool $confirm,
        ?string $preferredRowId = null,
        ?string $onlySeatRowId = null,
    ): ?array {
        $categories = $claim->resource_type_ids;
        $min = (int) $claim->row_seats_min;
        $max = (int) $claim->row_seats_max;
        $tried = [];

        if ($preferredRowId !== null && $onlySeatRowId === null) {
            $tried[] = $preferredRowId;
            $row = $this->rows->lockIfFitting($preferredRowId, $claim->brand_id, $claim->event_id, $categories, $min, $max, $window);
            $taken = $row === null ? null : $this->takeLockedRow($claim, $row, $categories, $window, $holdMinutes, $confirm);

            if ($taken !== null) {
                return $taken;
            }
        }

        for ($attempt = count($tried); $attempt < self::MAX_ROW_ATTEMPTS; $attempt++) {
            $row = $this->rows->lockNext($claim->brand_id, $claim->event_id, $categories, $min, $max, $window, $tried, $onlySeatRowId);

            if ($row === null) {
                return null;
            }

            $tried[] = $row->id;
            $taken = $this->takeLockedRow($claim, $row, $categories, $window, $holdMinutes, $confirm);

            if ($taken !== null) {
                return $taken;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $categories
     * @return array{row: SeatRow, bookings: list<ResourceBooking>}|null
     */
    private function takeLockedRow(ResourceClaim $claim, SeatRow $row, array $categories, ResourceEventWindow $window, int $holdMinutes, bool $confirm): ?array
    {
        $members = $this->rows->emptyMembers($row, $categories, $window);

        if ($members === null) {
            // Taken or changed since the candidate query's snapshot.
            return null;
        }

        try {
            $bookings = DB::transaction(fn (): array => $this->holdEveryPlace($claim, $members, $window, $holdMinutes, $confirm));
        } catch (ResourceUnavailableException) {
            $this->recordRowHold($claim, RowHoldRecorded::LOST_RACE, $row->id, whateverHappens: true);
            AfterSettlement::dispatch(new ResourceBookingRefused(
                brandId: $claim->brand_id,
                eventId: $claim->event_id,
                registrationId: $claim->registration_id,
                reason: 'unavailable',
            ));

            return null;
        }

        return ['row' => $row, 'bookings' => $bookings];
    }

    /**
     * @param  Collection<int, BookableResource>  $members  in ascending id order
     * @return list<ResourceBooking>
     */
    private function holdEveryPlace(ResourceClaim $claim, Collection $members, ResourceEventWindow $window, int $holdMinutes, bool $confirm): array
    {
        $bookings = [];

        foreach ($members as $place) {
            $booking = $this->hold->handle(
                resource: $place,
                holderType: ResourceBooking::HOLDER_REGISTRATION,
                holderId: $claim->registration_id,
                startsAt: $window->starts_at,
                endsAt: $window->ends_at,
                quantity: 1,
                registrationId: $claim->registration_id,
                claimId: $claim->id,
                holdMinutes: $holdMinutes,
            );

            $bookings[] = $confirm ? $this->confirm->handle($booking) : $booking;
        }

        return $bookings;
    }

    /**
     * Whether a statement failed because the database aborted the
     * transaction: a deadlock (`40P01`) or a serialisation failure
     * (`40001`) — Laravel's `DeadlockException` included, which keeps the
     * driver's message.
     */
    private static function isConcurrencyFailure(Throwable $exception): bool
    {
        $code = (string) $exception->getCode();

        if ($code === '40P01' || $code === '40001') {
            return true;
        }

        return $exception instanceof PDOException
            && (str_contains($exception->getMessage(), 'deadlock detected')
                || str_contains($exception->getMessage(), 'could not serialize access')
                || str_contains($exception->getMessage(), '40P01')
                || str_contains($exception->getMessage(), '40001'));
    }

    /**
     * The attempt was aborted by the database (design §6.3): recorded once the
     * outermost transaction has rolled back, never inside the aborted one.
     */
    private function recordDeadlock(string $brandId, string $eventId, string $registrationId, ?string $claimId = null): void
    {
        AfterSettlement::dispatch(new ResourceBookingRefused(
            brandId: $brandId,
            eventId: $eventId,
            registrationId: $registrationId,
            reason: 'deadlock',
        ));
        AfterSettlement::dispatch(new RowHoldRecorded(
            brandId: $brandId,
            eventId: $eventId,
            registrationId: $registrationId,
            outcome: RowHoldRecorded::DEADLOCK,
            claimId: $claimId,
        ));
    }

    /**
     * `held`, `confirmed`, `retaken` and `expired` count only once committed;
     * `none_free` and `lost_race` happened whether the caller then commits or
     * rolls back (`$whateverHappens`).
     */
    private function recordRowHold(ResourceClaim $claim, string $outcome, ?string $seatRowId = null, bool $whateverHappens = false): void
    {
        $event = new RowHoldRecorded(
            brandId: $claim->brand_id,
            eventId: $claim->event_id,
            registrationId: $claim->registration_id,
            outcome: $outcome,
            claimId: $claim->id,
            seatRowId: $seatRowId ?? $claim->seat_row_id,
        );

        if ($whateverHappens) {
            AfterSettlement::dispatch($event);

            return;
        }

        AfterCommit::dispatch($event);
    }
}
