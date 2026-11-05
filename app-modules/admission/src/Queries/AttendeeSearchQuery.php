<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Support\TicketReference;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Search\LikeTerm;

/**
 * The tickets of the given brands across their events, for the console search
 * (#677, D-SRC-06). `AttendeeListQuery` is bound to one event's `EventSummary`
 * and carries the check-in joins; a search wants neither, so this is its
 * cross-event counterpart under the same capability (`check-in-attendees`),
 * narrowed to the console scope the same way, and matching the same columns
 * (`AttendeeListQuery::SEARCH_COLUMNS`, the ticket reference as typed
 * included) with `%` and `_` literal.
 *
 * Arguments: `[0]` brand ULIDs (narrowed to the console scope), `[1]` the
 * search term, `[2]` an optional event ULID. Each row carries what the
 * attendee list shows of a ticket, joined in one statement so a page of hits
 * costs no query per row: `holder_name`, `holder_email`, `buyer_name`,
 * `buyer_email`, `type_name` and `event_name` (empty before the event's
 * summary arrived).
 *
 * @implements Query<Admission>
 */
final class AttendeeSearchQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::CheckInAttendees;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);
        $term = is_string($arguments[1] ?? null) ? trim($arguments[1]) : '';
        $eventId = is_string($arguments[2] ?? null) ? $arguments[2] : null;

        $query = Admission::withoutBrandScope()
            ->whereIn('admissions.brand_id', $brandIds)
            ->when($eventId !== null, fn (Builder $inner) => $inner->where('admissions.event_id', $eventId))
            ->leftJoin('admission_people as holder', 'holder.id', '=', 'admissions.holder_user_id')
            ->leftJoin('admission_people as buyer', 'buyer.id', '=', 'admissions.buyer_user_id')
            ->leftJoin('admission_registration_summaries as summary', function ($join): void {
                $join->on('summary.registration_id', '=', 'admissions.registration_id')
                    ->on('summary.brand_id', '=', 'admissions.brand_id');
            })
            ->leftJoin('admission_event_summaries as event', function ($join): void {
                $join->on('event.event_id', '=', 'admissions.event_id')
                    ->on('event.brand_id', '=', 'admissions.brand_id');
            })
            ->select([
                'admissions.*',
                'holder.display_name as holder_name',
                'holder.email as holder_email',
                'buyer.display_name as buyer_name',
                'buyer.email as buyer_email',
                'summary.type_name as type_name',
                'event.name as event_name',
            ]);

        if ($term === '') {
            return $query;
        }

        $fragment = TicketReference::searchFragment($term);

        // Accent-insensitive, and the holder's and buyer's names may match by
        // similarity in the fuzzy pass (LikeTerm); the reference and ids never.
        $query->where(function (Builder $inner) use ($term, $fragment): void {
            LikeTerm::addMatches($inner, $term, AttendeeListQuery::SEARCH_COLUMNS);

            if ($fragment !== '') {
                $inner->orWhere('admissions.id', 'ilike', '%'.LikeTerm::escape($fragment).'%');
            }
        });

        return LikeTerm::rank($query, $term, [
            'holder.display_name', 'buyer.display_name', 'holder.username', 'buyer.username',
            'holder.email', 'buyer.email', 'summary.type_name',
        ]);
    }
}
