<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Support\CheckInDay;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Admission\Support\TicketReference;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The attendee list of one event (attendee-list design §4.1, §4.2, #329):
 * one row per admission, with its holder and buyer from `admission_people`,
 * its type and status from `admission_registration_summaries`, and its latest
 * accepted check-in on the current event day from
 * `Support\LatestAcceptedCheckIn`'s `DISTINCT ON` subquery, joined to the
 * checkpoint for the source. The caller paginates (`BuildAttendeePage`) or
 * takes every row (print view, export): one page is a count and a select
 * whatever its size (`Model::shouldBeStrict()`).
 *
 * Arguments: `[0]` the event's `EventSummary` (found by `AttendeeEventQuery`),
 * `[1]` the search term or null, `[2]` the filters as
 * `HasDataTableQuery::resolveFilters()` resolved them against `FILTERS`, `[3]`
 * the sort `{column, direction}`, `[4]` the `CheckInDay` the caller resolved
 * once (`LatestAcceptedCheckIn::day()`), which it needs again for the owed
 * door checks. The event's brand is held to the console scope again: a
 * Query is the only line of defence of a read.
 *
 * Runs on the admin host, where `BrandScope` reads nothing, so the brand is
 * always the event summary's own and every table is joined on it explicitly
 * (`.ai/rules/app-modules-src.md`). `admission_people` is not brand-owned.
 *
 * **Search** (§4.2) is one case-insensitive partial match, OR-ed across the
 * holder's and the buyer's name, username and email, the admission id, the
 * registration id and the ticket type label, plus the reference as typed —
 * `TicketReference::searchFragment()` drops the hyphen, and `ILIKE` ignores
 * case. `%`, `_` and `\` in the term are escaped, so they match themselves.
 * No trigram index of its own: the list is per event (§4.2). The console search
 * (`AttendeeSearchQuery`, #677) runs the same match across events.
 *
 * **Filters** are two independent dimensions. `presence`: `in` is a latest
 * accepted direction of `in` on the day; `not_in` is its exact complement
 * (none on the day, or `out`), so the two partition the list. `view`:
 * `unassigned` has no holder; `revoked` is revoked.
 *
 * **Sorts:** `activity` (the latest accepted `scanned_at`, nulls last),
 * `name` (the holder's name, else the buyer's, nulls last) and `seat` (#103:
 * the ref in natural order, so A-2 comes before A-10, unseated last in both
 * directions), each with the admission id as the tiebreak so a page boundary
 * is stable.
 *
 * **Seat** (#103) is the ticket's own place from `admission_seats`, else the
 * places its registration holds without a binding from
 * `admission_registration_seats`, listed in natural order. The two filters
 * `ticket_type` (the type label, else the role) and `seat_type` (the seat
 * category, bound or unbound) read the same joins.
 *
 * @implements Query<Admission>
 */
final class AttendeeListQuery implements Query
{
    use NarrowsToConsoleScope;

    public const string SORT_ACTIVITY = 'activity';

    public const string SORT_NAME = 'name';

    public const string SORT_SEAT = 'seat';

    /** @var list<string> */
    public const array SORTS = [self::SORT_ACTIVITY, self::SORT_NAME, self::SORT_SEAT];

    /** What the print view and the export offer: a paper list is read by seat or by name, never by scan time. */
    public const array LIST_SORTS = [self::SORT_NAME, self::SORT_SEAT];

    /**
     * `ticket_type` is a registration type label and `seat_type` a seat
     * category id (#103): open sets, offered by `AttendeeFilterOptions`.
     *
     * @var array<string, list<string>|null>
     */
    public const array FILTERS = [
        'presence' => ['in', 'not_in'],
        'view' => ['unassigned', 'revoked'],
        'ticket_type' => null,
        'seat_type' => null,
    ];

    /**
     * What the list searches (§4.2), by the aliases its joins give. The
     * console search (`AttendeeSearchQuery`, #677) matches the same columns
     * on its own joins under the same aliases.
     *
     * @var list<string>
     */
    public const array SEARCH_COLUMNS = [
        'holder.display_name', 'holder.username', 'holder.email',
        'buyer.display_name', 'buyer.username', 'buyer.email',
        'admissions.id', 'admissions.registration_id', 'summary.type_name',
    ];

    public static function capability(): BackedEnum
    {
        return Permission::CheckInAttendees;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EventSummary $event */
        $event = $arguments[0];
        /** @var string|null $search */
        $search = $arguments[1] ?? null;
        /** @var array<string, string|null> $filters */
        $filters = $arguments[2] ?? [];
        /** @var array{column: string, direction: 'asc'|'desc'} $sort */
        $sort = $arguments[3] ?? ['column' => self::SORT_NAME, 'direction' => 'asc'];
        /** @var CheckInDay $day */
        $day = $arguments[4];

        $brandId = $event->brand_id;
        $eventId = $event->event_id;

        $query = Admission::withoutBrandScope()
            ->whereIn('admissions.brand_id', $this->withinScope($actor, [$brandId]))
            ->where('admissions.event_id', $eventId)
            ->leftJoin('admission_people as holder', 'holder.id', '=', 'admissions.holder_user_id')
            ->leftJoin('admission_people as buyer', 'buyer.id', '=', 'admissions.buyer_user_id')
            ->leftJoin('admission_registration_summaries as summary', function (JoinClause $join): void {
                $join->on('summary.registration_id', '=', 'admissions.registration_id')
                    ->on('summary.brand_id', '=', 'admissions.brand_id');
            })
            ->leftJoin('admission_seats as seat', function (JoinClause $join): void {
                $join->on('seat.admission_id', '=', 'admissions.id')
                    ->on('seat.brand_id', '=', 'admissions.brand_id');
            })
            ->leftJoinSub(
                $this->unboundSeats($brandId, $eventId),
                'regseat',
                'regseat.registration_id',
                '=',
                'admissions.registration_id',
            )
            ->leftJoinSub(
                LatestAcceptedCheckIn::perAdmission($brandId, $eventId, $day->dayId),
                'latest',
                'latest.admission_id',
                '=',
                'admissions.id',
            )
            ->select([
                'admissions.*',
                'holder.display_name as holder_name',
                'holder.username as holder_username',
                'holder.email as holder_email',
                'buyer.display_name as buyer_name',
                'buyer.email as buyer_email',
                'summary.type_name as type_name',
                'summary.status as registration_status',
                'latest.direction as last_direction',
                'latest.scanned_at as last_scanned_at',
                'latest.checkpoint_kind as last_checkpoint_kind',
                DB::raw('coalesce(seat.place_label, regseat.labels) as seat_label'),
                // ADR-0090 (#615): the own seat's row, and the one row all of
                // a registration's unbound places are in — `AttendeeRowData`
                // words them (the locale is the viewer's, not the query's).
                DB::raw('seat.seat_row_label as seat_row_label'),
                DB::raw('case when seat.id is not null then 1 else 0 end as has_own_seat'),
                DB::raw('regseat.row_label as unbound_row_label'),
                DB::raw('case when seat.id is not null then seat.resource_type_name else regseat.type_names end as seat_category'),
            ]);

        $this->search($query, $search);
        $this->filter($query, $filters);

        $direction = $sort['direction'] === 'desc' ? 'desc' : 'asc';

        if ($sort['column'] === self::SORT_NAME) {
            $query->orderByRaw("coalesce(holder.display_name, buyer.display_name) {$direction} nulls last");
        } elseif ($sort['column'] === self::SORT_SEAT) {
            $query->orderByRaw('coalesce('.self::naturalKey('seat.place_label')." , regseat.sort_key) {$direction} nulls last")
                ->orderByRaw('coalesce(holder.display_name, buyer.display_name) asc nulls last');
        } else {
            $query->orderByRaw("latest.scanned_at {$direction} nulls last");
        }

        return $query->orderBy('admissions.id');
    }

    /**
     * A sort key that compares digit runs as numbers: every run is padded to
     * ten digits, so `A-2` < `A-10` without an ICU collation. Postgres only.
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    public static function naturalKey(string $column): string
    {
        return "regexp_replace(regexp_replace({$column}, '(\\d+)', '0000000000\\1', 'g'), '\\d*(\\d{10})', '\\1', 'g')";
    }

    /**
     * `%`, `_` and the escape character itself match literally (Postgres'
     * default `LIKE` escape is `\`).
     */
    public static function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /**
     * The places each registration of the event holds without a ticket
     * binding, one row per registration: its labels and category names in
     * natural order, the lowest natural key to sort on, the category ids and,
     * when all of them are in one row (ADR-0090), that row's label.
     */
    private function unboundSeats(string $brandId, string $eventId): QueryBuilder
    {
        $key = self::naturalKey('place_label');

        return DB::table('admission_registration_seats')
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->groupBy('registration_id')
            ->select('registration_id')
            ->selectRaw("string_agg(place_label, ', ' order by {$key}, place_label) as labels")
            ->selectRaw('string_agg(distinct resource_type_name, \', \') as type_names')
            ->selectRaw("min({$key}) as sort_key")
            // One row for all of them (a row ticket's unpicked seats): the
            // label of the single row every unbound place is in, else null.
            ->selectRaw('case when count(*) = count(seat_row_id) and count(distinct seat_row_id) = 1 then min(seat_row_label) end as row_label')
            ->selectRaw('array_agg(distinct resource_type_id::text) as type_ids');
    }

    /**
     * @param  Builder<Admission>  $query
     */
    private function search(Builder $query, ?string $search): void
    {
        $term = trim((string) $search);

        if ($term === '') {
            return;
        }

        $pattern = '%'.self::escapeLike($term).'%';
        $fragment = TicketReference::searchFragment($term);

        $query->where(function (Builder $inner) use ($pattern, $fragment): void {
            foreach (self::SEARCH_COLUMNS as $column) {
                $inner->orWhere($column, 'ilike', $pattern);
            }

            if ($fragment !== '') {
                $inner->orWhere('admissions.id', 'ilike', '%'.self::escapeLike($fragment).'%');
            }
        });
    }

    /**
     * @param  Builder<Admission>  $query
     * @param  array<string, string|null>  $filters
     */
    private function filter(Builder $query, array $filters): void
    {
        match ($filters['presence'] ?? null) {
            'in' => $query->where('latest.direction', 'in'),
            'not_in' => $query->where(fn (Builder $inner) => $inner
                ->whereNull('latest.direction')
                ->orWhere('latest.direction', '<>', 'in')),
            default => null,
        };

        match ($filters['view'] ?? null) {
            'unassigned' => $query->whereNull('admissions.holder_user_id'),
            'revoked' => $query->where('admissions.state', AdmissionState::Revoked->value),
            default => null,
        };

        if (($filters['ticket_type'] ?? null) !== null) {
            $query->whereRaw('coalesce(summary.type_name, admissions.role) = ?', [$filters['ticket_type']]);
        }

        if (($filters['seat_type'] ?? null) !== null) {
            $query->where(fn (Builder $inner) => $inner
                ->where('seat.resource_type_id', $filters['seat_type'])
                ->orWhere(fn (Builder $unbound) => $unbound
                    ->whereNull('seat.id')
                    ->whereRaw('?::text = any(regseat.type_ids)', [$filters['seat_type']])));
        }
    }
}
