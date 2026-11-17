<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Resources\Data\RowTargetData;
use Konventix\Resources\Data\RowTicketData;
use Konventix\Resources\Data\RowTicketSeatData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\RowAwaiting;
use Konventix\Resources\Enums\RowTicketStatus;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\SeatRow;

/**
 * The reads behind a row ticket's screens (ADR-0090, design §7.3/§7.4): the
 * organiser's Row tickets tab, for claims `RowClaimsAdminQuery` found, and the
 * rows a claim the caller has already proven may move to — the organiser's
 * move dialog (`SeatClaimsAdminQuery`) and the buyer's "Change row"
 * (`MySeatClaimQuery`). No capability of its own (the R17/R18 pattern); every
 * query escapes `BrandScope` and bounds itself by the claims' brands, so the
 * admin host and the brand host read the same.
 *
 * The status (`RowTicketStatus`) is the bookings' and the tickets', refined
 * by #614's projection of what an unconfirmed registration waits for
 * (`awaiting`, `settlement_due_on`); a transfer is overdue past its due day on
 * the brand's calendar, as the pending list computes it.
 */
final class RowTicketsReader
{
    /** The organiser may leave the size range upwards without a bound (design §7.3, I5). */
    private const int NO_UPPER_BOUND = 100_000;

    public function __construct(
        private readonly UserDirectory $directory,
        private readonly FittingSeatRows $rows,
        private readonly BrandTimezones $timezones,
    ) {}

    /**
     * A bounded number of queries, whatever the number of claims.
     *
     * @param  Collection<int, ResourceClaim>  $claims
     * @param  list<string>  $brandIds
     * @return list<RowTicketData>
     */
    public function tickets(Collection $claims, array $brandIds, bool $mayOpenRegistrations): array
    {
        if ($claims->isEmpty()) {
            return [];
        }

        $seatRows = SeatRow::withoutBrandScope()->withTrashed()
            ->whereIn('id', $claims->pluck('seat_row_id')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id');

        $bookings = ResourceBooking::withoutBrandScope()
            ->whereIn('claim_id', $claims->pluck('id')->all())
            ->whereIn('state', BookingState::occupyingValues())
            ->get(['id', 'claim_id', 'resource_id', 'admission_id', 'state', 'hold_expires_at'])
            ->groupBy('claim_id');

        $refs = BookableResource::withoutBrandScope()->withTrashed()
            ->whereIn('id', $bookings->flatten(1)->whereNotNull('admission_id')->pluck('resource_id')->unique()->values()->all())
            ->get(['id', 'ref', 'label'])
            ->mapWithKeys(static fn (BookableResource $place): array => [$place->id => (string) ($place->ref ?? $place->label)]);

        $tickets = ClaimAdmissions::forClaims($claims);

        $names = $this->directory->namesFor(
            array_values(array_unique(array_filter(array_merge(
                $claims->pluck('registrant_user_id')->all(),
                collect($tickets)->flatten(1)->pluck('holder_user_id')->all(),
            )))),
            $brandIds,
        );
        $nameOf = static fn (?string $userId): ?string => $userId === null ? null : ($names[$userId]['name'] ?? substr($userId, -8));
        $usernameOf = static fn (?string $userId): ?string => $userId === null ? null : ($names[$userId]['username'] ?? null);

        $today = [];

        return array_values($claims->map(function (ResourceClaim $claim) use ($seatRows, $bookings, $refs, $tickets, $nameOf, $usernameOf, $mayOpenRegistrations, &$today): RowTicketData {
            /** @var Collection<int, ResourceBooking> $own */
            $own = $bookings->get($claim->id, collect());
            $seatOf = $own->whereNotNull('admission_id')->keyBy('admission_id');
            $admissions = $tickets[(string) $claim->getKey()] ?? collect();
            $row = $claim->seat_row_id === null ? null : $seatRows->get($claim->seat_row_id);
            $holdClock = $own->filter(static fn (ResourceBooking $booking): bool => $booking->state === BookingState::Held && $booking->hold_expires_at !== null)
                ->sortBy('hold_expires_at')
                ->first()?->hold_expires_at;
            $status = $this->status($claim, $own, $admissions->count());
            $dueOn = $status === RowTicketStatus::AwaitingTransfer ? $claim->settlement_due_on?->toDateString() : null;
            $today[$claim->brand_id] ??= CarbonImmutable::now($this->timezones->for($claim->brand_id))->toDateString();

            return new RowTicketData(
                claimId: $claim->id,
                registrationId: $claim->registration_id,
                registrationUrl: $mayOpenRegistrations ? route('admin.registrations.show', $claim->registration_id) : null,
                buyerName: $nameOf($claim->registrant_user_id),
                buyerUsername: $usernameOf($claim->registrant_user_id),
                seatRowId: $own->isEmpty() ? null : $claim->seat_row_id,
                rowLabel: $own->isEmpty() ? null : $row?->label,
                groupName: $claim->group_name,
                groupsOnly: (bool) $row?->groups_only,
                people: $admissions->count(),
                seatCount: $own->count(),
                picked: $seatOf->count(),
                status: $status,
                holdExpiresAt: $holdClock?->toIso8601String(),
                dueOn: $dueOn,
                overdue: $dueOn !== null && $dueOn < $today[$claim->brand_id],
                tickets: array_values($admissions->values()->map(static function (ResourceAdmission $admission, int $index) use ($seatOf, $refs, $nameOf, $usernameOf): RowTicketSeatData {
                    $booking = $seatOf->get($admission->id);

                    return new RowTicketSeatData(
                        admissionId: $admission->id,
                        number: $index + 1,
                        holderName: $nameOf($admission->holder_user_id),
                        holderUsername: $usernameOf($admission->holder_user_id),
                        placeId: $booking?->resource_id,
                        placeRef: $booking === null ? null : ($refs->get($booking->resource_id) ?? null),
                        bookingId: $booking?->id,
                    );
                })->all()),
            );
        })->all());
    }

    /**
     * The size range of the rows `$claim` could move to: the buyer's within
     * the type's range, the organiser's from the number of people upwards
     * (design §7.3 step 2).
     *
     * @return array{0: int, 1: int}
     */
    public function targetRange(ResourceClaim $claim, string $actorType): array
    {
        $min = (int) $claim->row_seats_min;
        $max = (int) $claim->row_seats_max;

        if ($actorType !== SeatRace::ACTOR_REGISTRANT) {
            $people = ResourceAdmission::withoutBrandScope()
                ->where('brand_id', $claim->brand_id)
                ->where('registration_id', $claim->registration_id)
                ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
                ->count();
            $min = $people > 0 ? max(2, $people) : max(2, $min);
            $max = self::NO_UPPER_BOUND;
        }

        return [$min, $max];
    }

    /**
     * The rows `$claim` could move to now, in first-fit order: completely
     * empty, open to its categories; the buyer's within the size range, the
     * organiser's from the number of people upwards (design §7.3 step 2).
     *
     * @return list<RowTargetData>
     */
    public function targets(ResourceClaim $claim, string $actorType): array
    {
        $window = ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id);

        if ($window === null || ! $claim->isRowClaim() || $claim->state === ClaimState::Released) {
            return [];
        }

        [$min, $max] = $this->targetRange($claim, $actorType);

        $rows = $this->rows->emptyRows($claim->brand_id, $claim->event_id, $claim->resource_type_ids, $min, $max, $window)
            ->reject(static fn (SeatRow $row): bool => $row->id === $claim->seat_row_id && $claim->state === ClaimState::Placed)
            ->values();

        return $this->targetsOf($claim, $rows);
    }

    /**
     * The rows a Query found, in the shape of a target (`RowMoveTargetsQuery`).
     *
     * @param  EloquentCollection<int, SeatRow>  $rows
     * @return list<RowTargetData>
     */
    public function targetsOf(ResourceClaim $claim, EloquentCollection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $places = BookableResource::withoutBrandScope()
            ->where('brand_id', $claim->brand_id)
            ->whereIn('seat_row_id', $rows->modelKeys())
            ->orderBy('seat_row_position')
            ->get(['id', 'seat_row_id', 'zone_id', 'plan_id'])
            ->groupBy('seat_row_id');

        $planIds = array_values(array_map(strval(...), $rows->pluck('plan_id')->unique()->all()));
        $planNames = Plan::withoutBrandScope()->whereIn('id', $planIds)->pluck('name', 'id');
        $zones = PlanZoneLabels::forPlans($planIds);

        return array_values($rows->map(static function (SeatRow $row) use ($places, $planNames, $zones, $claim): RowTargetData {
            /** @var Collection<int, BookableResource> $members */
            $members = $places->get($row->id, collect());
            $zoneId = $members->pluck('zone_id')->filter()->sort()->first();

            return new RowTargetData(
                id: $row->id,
                label: $row->label,
                planId: $row->plan_id,
                planName: (string) ($planNames[$row->plan_id] ?? ''),
                zone: $zoneId === null ? null : ($zones[$row->plan_id][$zoneId] ?? null),
                seatCount: $row->seat_count,
                groupsOnly: $row->groups_only,
                fitsRange: $row->seat_count >= (int) $claim->row_seats_min && $row->seat_count <= (int) $claim->row_seats_max,
                placeIds: array_values(array_map(strval(...), $members->pluck('id')->all())),
            );
        })->all());
    }

    /**
     * The row a move of `$claim` names, looked up inside the claim's brand
     * and event: another event's row reads as a refusal, not as a row to move
     * onto (the `SeatAssignmentReader::transferTarget()` rule).
     */
    public function targetRow(ResourceClaim $claim, string $seatRowId): ?SeatRow
    {
        /** @var SeatRow|null */
        return SeatRow::withoutBrandScope()
            ->where('brand_id', $claim->brand_id)
            ->where('event_id', $claim->event_id)
            ->find($seatRowId);
    }

    /**
     * The row `$claim` holds now, in the shape of a target, or null without
     * one — the buyer's "Change row" page names it.
     */
    public function currentRow(ResourceClaim $claim): ?RowTargetData
    {
        if ($claim->seat_row_id === null || $claim->state !== ClaimState::Placed) {
            return null;
        }

        $row = SeatRow::withoutBrandScope()->withTrashed()->where('brand_id', $claim->brand_id)->find($claim->seat_row_id);

        if ($row === null) {
            return null;
        }

        $members = BookableResource::withoutBrandScope()
            ->where('brand_id', $claim->brand_id)
            ->where('seat_row_id', $row->id)
            ->orderBy('seat_row_position')
            ->get(['id', 'zone_id']);
        $zoneId = $members->pluck('zone_id')->filter()->sort()->first();

        return new RowTargetData(
            id: $row->id,
            label: $row->label,
            planId: $row->plan_id,
            planName: (string) Plan::withoutBrandScope()->whereKey($row->plan_id)->value('name'),
            zone: $zoneId === null ? null : (PlanZoneLabels::forPlans([$row->plan_id])[$row->plan_id][$zoneId] ?? null),
            seatCount: $row->seat_count,
            groupsOnly: $row->groups_only,
            fitsRange: true,
            placeIds: array_values(array_map(strval(...), $members->modelKeys())),
        );
    }

    /**
     * @param  Collection<int, ResourceBooking>  $bookings  the claim's occupying bookings
     */
    private function status(ResourceClaim $claim, Collection $bookings, int $people): RowTicketStatus
    {
        if ($bookings->isEmpty() || $claim->seat_row_id === null) {
            return RowTicketStatus::WithoutRow;
        }

        if ($bookings->contains(static fn (ResourceBooking $booking): bool => $booking->state === BookingState::Held && $booking->hold_expires_at !== null)) {
            return RowTicketStatus::Held;
        }

        if ($people > 0) {
            return RowTicketStatus::Seated;
        }

        $held = $bookings->contains(static fn (ResourceBooking $booking): bool => $booking->state === BookingState::Held);

        return match ($claim->awaiting) {
            RowAwaiting::Approval => RowTicketStatus::AwaitingApproval,
            RowAwaiting::Invoice => RowTicketStatus::AwaitingInvoice,
            RowAwaiting::BankTransfer => RowTicketStatus::AwaitingTransfer,
            RowAwaiting::OnSite => RowTicketStatus::AwaitingDoorPayment,
            null => $held ? RowTicketStatus::AwaitingConfirmation : RowTicketStatus::AwaitingPayment,
        };
    }
}
