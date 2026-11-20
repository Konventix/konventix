<?php

declare(strict_types=1);

namespace Konventix\Registration\Stats;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Seating\RowSeating;
use Konventix\Registration\Data\TicketStatsRowData;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\TicketStatsState;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\RegistrationFormCache;

/**
 * The one answer to "how many tickets of this event are sold, and how many
 * are left" for a public page (D-REG-25, D-REG-26): the `ticket-stats` block
 * reads it, and nothing else does. `EventRegistrationStats` is the console's
 * reader (it loads every registration row into PHP and takes its
 * authorization from the console scope); this one is SQL aggregates behind
 * the brand cache, for a page thousands of visitors open at once.
 *
 * What the numbers mean:
 *
 * - **Sold** is the units of the *active* registrations (`Submitted`,
 *   `Approved`, `Confirmed` — a cart hold is a `Submitted` registration and
 *   counts), `SUM(COALESCE(quota_units, quantity))` per type: seats, so a row
 *   ticket counts its row's seats, not its one purchase (#611, D-REG-28).
 *   Never `quota.consumed`: a blocked
 *   place and a place reserved for the organisation consume a unit exactly as
 *   a sale does (`AdjustQuotaOnPlaceSupplyChanged`), and so does an open
 *   waitlist offer, but none of them is a ticket somebody bought.
 * - **Available** is what a visitor can still buy: `capacity - consumed` of
 *   the quota, so a blocked place is not available either.
 * - **Total** is what the quota can sell at all: the capacity minus the
 *   units it holds *without* a ticket behind them (`consumed` minus the units
 *   of the active registrations of the types counted as sold — so a sale of a
 *   type that takes no place, or of another event on a shared quota, is held
 *   like a block, and sold plus available is the total, #811).
 *   With no block or reservation that is the capacity itself; with ten
 *   blocked places a quota of 100 is a total of 90, so "sold" and "available"
 *   still add up to it and a sold-out event does not read "90 of 100".
 *
 * A group of types (one type, or the event sum) has one ceiling, not the sum
 * of its types' ceilings, because a quota can be shared (D-REG-26): sold is
 * the active registrations of the group's types, each once; total and
 * available come from the distinct quotas of those types, where a quota that
 * covers *every* type of the group (the event capacity) replaces the narrower
 * ones. Several such quotas are conjunctive — a registration consumes a unit
 * in each — so the tightest decides. A group with a type that draws on no
 * quota at all has no ceiling: total and available are null — but only a
 * type that takes a place at the event can take it away (D-REG-33).
 *
 * A type whose grants hold neither an admission nor a seating grant (none at
 * all, or resource claims only) occupies nothing, so the snapshot leaves it
 * out entirely: it is no row of a per-type block, its sold units are in no
 * sum, and its lack of a quota does not turn the event's ceiling into null.
 * A selection of such types alone is an empty selection (`rows()` answers
 * nothing, the block reads `notFound`). A type that grants an admission or a
 * seat and draws on no quota still means "no ceiling".
 *
 * - **Held** is the part of a quota's consumed units that sit in an open
 *   cart (`Registration::openUnpaid()` with a `cart_hold_expires_at`): places
 *   the quota hands back when the hold lapses. It never leaves this class as
 *   a number. It only decides *which word* a full row gets: `in-carts`
 *   instead of `sold-out` when the group would have places again were its
 *   holds released, so the page does not promise "sold out" for something
 *   that can lift in minutes (#706).
 *
 * The aggregates are cached per event, once for all blocks and selections
 * (the snapshot), as plain arrays for 30 seconds in the event's scope. A
 * registration does not move the scope: the short TTL is the freshness, and
 * bumping it per sale would turn the cache off exactly during the sale rush
 * it exists for. A write to a type does (`InvalidateShopOffers`). The
 * time-dependent part — the state — is computed from the snapshot's sales
 * windows when a block resolves, never cached with the numbers.
 *
 * A row ticket type with no completely empty fitting row left reads
 * `sold-out` whatever its quota still has (#612, design §5.4): Resources
 * counts the rows through Platform's `Seating\RowSeating` when the snapshot
 * is computed, so the answer is as fresh as the numbers (R6).
 *
 * @phpstan-type SnapshotType array{id: string, name: string, visibility: string, salesStart: string|null, salesEnd: string|null, sold: int, quotaIds: list<string>, rowSoldOut?: bool}
 * @phpstan-type SnapshotQuota array{total: int, available: int, held: int}
 * @phpstan-type Snapshot array{types: list<SnapshotType>, quotas: array<string, SnapshotQuota>}
 */
final class PublicTicketStats
{
    /** How long the aggregates of one event are served without asking the database again. */
    public const int SNAPSHOT_TTL_SECONDS = 30;

    public function __construct(private readonly BrandCache $cache) {}

    /**
     * One event's aggregates, from the event's cache scope.
     *
     * @return Snapshot
     */
    public function snapshot(string $brandId, string $eventId): array
    {
        /** @var Snapshot */
        return $this->cache->rememberIn(
            $brandId,
            RegistrationFormCache::scopeFor($eventId),
            'ticket-stats',
            fn (): array => $this->compute($brandId, $eventId),
            self::SNAPSHOT_TTL_SECONDS,
        );
    }

    /**
     * The block's rows for a selection of the snapshot's types.
     *
     * `$perType` lists each selected type as a row of its own (named);
     * otherwise the selection is one row, the event sum. An empty selection
     * is every type of the event. With `$withNumbers` false the rows carry
     * their state and nothing else. The snapshot holds only the types that
     * occupy capacity (D-REG-33), so a selection of types that do not is as
     * empty as one of types that do not exist: no rows.
     *
     * @param  Snapshot  $snapshot
     * @param  list<string>  $typeIds
     * @return list<TicketStatsRowData>
     */
    public function rows(array $snapshot, array $typeIds, bool $perType, int $fewLeftThreshold, bool $withNumbers): array
    {
        $selected = $typeIds === []
            ? $snapshot['types']
            : array_values(array_filter($snapshot['types'], static fn (array $type): bool => in_array($type['id'], $typeIds, true)));

        if ($selected === []) {
            return [];
        }

        $now = CarbonImmutable::instance(now());

        if (! $perType) {
            return [$this->row(null, $selected, $snapshot['quotas'], $fewLeftThreshold, $withNumbers, $now)];
        }

        return array_map(
            fn (array $type): TicketStatsRowData => $this->row($type['name'], [$type], $snapshot['quotas'], $fewLeftThreshold, $withNumbers, $now),
            $selected,
        );
    }

    /**
     * @return Snapshot
     */
    private function compute(string $brandId, string $eventId): array
    {
        // A type that grants neither an admission nor a seat occupies nothing
        // and is not in the snapshot at all (D-REG-33): no row of its own, no
        // sold units, no missing quota to take the ceiling away from the rest.
        $types = RegistrationType::query()
            ->where('event_id', $eventId)
            ->orderBy('name')
            ->get(['id', 'name', 'visibility', 'sales_start', 'sales_end', 'grants', 'crew_seat_resource_type_id'])
            ->filter(static fn (RegistrationType $type): bool => $type->occupiesCapacity())
            ->values();

        if ($types->isEmpty()) {
            return ['types' => [], 'quotas' => []];
        }

        /** @var list<string> $typeIds */
        $typeIds = $types->pluck('id')->all();
        $active = array_map(static fn (RegistrationStatus $status): string => $status->value, EventRegistrationStats::ACTIVE_STATUSES);

        $links = DB::table('registration_type_quota')
            ->whereIn('registration_type_id', $typeIds)
            ->get(['registration_type_id', 'quota_id']);

        /** @var list<string> $quotaIds */
        $quotaIds = $links->pluck('quota_id')->unique()->values()->all();

        // Units, not rows: a registration of three tickets is three sold,
        // and a row ticket its row's seats (`quota_units`, D-REG-28).
        $sold = Registration::query()
            ->whereIn('registration_type_id', $typeIds)
            ->whereIn('status', $active)
            ->groupBy('registration_type_id')
            ->selectRaw('registration_type_id, SUM(COALESCE(quota_units, quantity)) as sold')
            ->pluck('sold', 'registration_type_id');

        $figures = $this->quotaFigures($brandId, $quotaIds, $typeIds, $active);

        $quotaIdsByType = [];

        foreach ($links as $link) {
            if (isset($figures[(string) $link->quota_id])) {
                $quotaIdsByType[(string) $link->registration_type_id][] = (string) $link->quota_id;
            }
        }

        return [
            'types' => array_values($types->map(fn (RegistrationType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'visibility' => $type->visibility->value,
                'salesStart' => $type->sales_start?->toIso8601String(),
                'salesEnd' => $type->sales_end?->toIso8601String(),
                'sold' => (int) ($sold[$type->id] ?? 0),
                'quotaIds' => $quotaIdsByType[$type->id] ?? [],
                'rowSoldOut' => $this->rowSoldOut($brandId, $eventId, $type),
            ])->all()),
            'quotas' => $figures,
        ];
    }

    /** A row ticket type without a fitting empty row (#612); false for every other type. */
    private function rowSoldOut(string $brandId, string $eventId, RegistrationType $type): bool
    {
        $grant = $type->rowGrant();

        if ($grant === null) {
            return false;
        }

        return app(RowSeating::class)->fittingRows(
            $brandId,
            $eventId,
            $grant->resourceTypeIds ?? [],
            (int) $grant->rowSeatsMin,
            (int) $grant->rowSeatsMax,
        ) === 0;
    }

    /**
     * What each quota can sell and still has to sell: `total` and
     * `available` as the class docblock defines them.
     *
     * @param  list<string>  $quotaIds
     * @param  list<string>  $typeIds  the types the snapshot counts as sold (#811)
     * @param  list<string>  $active  the status values that hold a unit
     * @return array<string, SnapshotQuota>
     */
    private function quotaFigures(string $brandId, array $quotaIds, array $typeIds, array $active): array
    {
        if ($quotaIds === []) {
            return [];
        }

        $quotas = Quota::query()->whereIn('id', $quotaIds)->get(['id', 'capacity', 'consumed']);

        // The units the active registrations of the types the snapshot counts
        // as sold account for: what `consumed` holds beyond it is a blocked
        // place, a reservation, a waitlist offer, or a sale of a type that
        // takes no place (a booth on the same quota, the crew's seats), which
        // is no ticket either. Counting those as attributed would put the
        // total one above sold plus available (#811). In the same
        // pass, the part that is an open cart hold: unpaid, not lapsed, not
        // on its way by transfer and with its hold still running, so the
        // quota gets those units back if the buyer walks away.
        $attributed = DB::table('registration_type_quota as link')
            ->join('registrations as registration', 'registration.registration_type_id', '=', 'link.registration_type_id')
            ->whereIn('link.quota_id', $quotaIds)
            ->whereIn('link.registration_type_id', $typeIds)
            ->where('registration.brand_id', $brandId)
            ->whereIn('registration.status', $active)
            ->groupBy('link.quota_id')
            ->selectRaw(
                'link.quota_id as quota_id, SUM(COALESCE(registration.quota_units, registration.quantity)) as units,'
                .' SUM(CASE WHEN registration.payment_status = ? AND registration.payable_lapsed_at IS NULL'
                .' AND registration.settlement_deferred_via IS NULL AND registration.cart_hold_expires_at > ?'
                .' THEN COALESCE(registration.quota_units, registration.quantity) ELSE 0 END) as held',
                [PaymentStatus::Pending->value, now()],
            )
            ->get()
            ->keyBy('quota_id');

        $figures = [];

        foreach ($quotas as $quota) {
            $blocked = max(0, $quota->consumed - (int) ($attributed[$quota->id]->units ?? 0));

            $figures[$quota->id] = [
                'total' => max(0, $quota->capacity - $blocked),
                'available' => $quota->remaining(),
                'held' => min((int) ($attributed[$quota->id]->held ?? 0), $quota->consumed),
            ];
        }

        return $figures;
    }

    /**
     * @param  list<SnapshotType>  $group
     * @param  array<string, SnapshotQuota>  $quotas
     */
    private function row(?string $name, array $group, array $quotas, int $fewLeftThreshold, bool $withNumbers, CarbonImmutable $now): TicketStatsRowData
    {
        $sold = array_sum(array_column($group, 'sold'));
        [$total, $available, $held] = $this->ceilingOf($group, $quotas);
        [$state, $salesStart] = $this->stateOf($group, $total, $available, $held, $fewLeftThreshold, $now);

        // Every type of the group a row ticket with no row to sell: sold out
        // however many seats the quota still counts (#612).
        if ($state !== TicketStatsState::BeforeSale && array_filter($group, static fn (array $type): bool => ! ($type['rowSoldOut'] ?? false)) === []) {
            $state = TicketStatsState::SoldOut;
        }

        return new TicketStatsRowData(
            name: $name,
            state: $state,
            salesStart: $salesStart,
            sold: $withNumbers ? $sold : null,
            total: $withNumbers ? $total : null,
            available: $withNumbers ? $available : null,
        );
    }

    /**
     * The group's ceiling (D-REG-26): `[total, available, held]`, the first
     * two null when a type of the group draws on no quota.
     *
     * @param  list<SnapshotType>  $group
     * @param  array<string, SnapshotQuota>  $quotas
     * @return array{int|null, int|null, int}
     */
    private function ceilingOf(array $group, array $quotas): array
    {
        $perType = array_column($group, 'quotaIds');

        foreach ($perType as $quotaIds) {
            if ($quotaIds === []) {
                return [null, null, 0];
            }
        }

        $covering = array_values(array_intersect(...$perType));

        if ($covering !== []) {
            usort($covering, static fn (string $a, string $b): int => [$quotas[$a]['available'], $quotas[$a]['total'], $a] <=> [$quotas[$b]['available'], $quotas[$b]['total'], $b]);

            $effective = [$covering[0]];
        } else {
            $effective = array_values(array_unique(array_merge(...$perType)));
        }

        return [
            array_sum(array_map(static fn (string $id): int => $quotas[$id]['total'], $effective)),
            array_sum(array_map(static fn (string $id): int => $quotas[$id]['available'], $effective)),
            array_sum(array_map(static fn (string $id): int => $quotas[$id]['held'], $effective)),
        ];
    }

    /**
     * The precedence: nothing on sale and a start ahead is `before-sale`;
     * then no place left is `sold-out` — even after the sale window closed,
     * because "sold out" is the more useful thing to read; then a closed
     * sale is `after-sale`; then few places left; then on sale. A full group
     * whose places would come back with its cart holds is `in-carts`, not
     * `sold-out` (#706).
     *
     * The few-left threshold is the organisation's, but never more than half
     * of the group's places: a threshold at or above the total would say "only
     * a few left" from the first ticket on, which is no information (#706).
     *
     * @param  list<SnapshotType>  $group
     * @return array{TicketStatsState, string|null}
     */
    private function stateOf(array $group, ?int $total, ?int $available, int $held, int $fewLeftThreshold, CarbonImmutable $now): array
    {
        $onSale = false;
        $upcoming = null;

        foreach ($group as $type) {
            $start = $type['salesStart'] === null ? null : CarbonImmutable::parse($type['salesStart']);
            $end = $type['salesEnd'] === null ? null : CarbonImmutable::parse($type['salesEnd']);

            if ($start !== null && $start->greaterThan($now)) {
                $upcoming = $upcoming === null || $start->lessThan($upcoming) ? $start : $upcoming;
            } elseif ($end === null || $end->greaterThan($now)) {
                $onSale = true;
            }
        }

        if ($total !== null) {
            $fewLeftThreshold = min($fewLeftThreshold, intdiv($total, 2));
        }

        return match (true) {
            ! $onSale && $upcoming !== null => [TicketStatsState::BeforeSale, $upcoming->toIso8601String()],
            $available !== null && $available <= 0 && $held > 0 => [TicketStatsState::InCarts, null],
            $available !== null && $available <= 0 => [TicketStatsState::SoldOut, null],
            ! $onSale => [TicketStatsState::AfterSale, null],
            $available !== null && $fewLeftThreshold > 0 && $available <= $fewLeftThreshold => [TicketStatsState::FewLeft, null],
            default => [TicketStatsState::OnSale, null],
        };
    }
}
