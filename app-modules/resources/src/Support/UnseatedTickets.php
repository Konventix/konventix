<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\ResourceAdmission;

/**
 * "A ticket without a seat" (#614, design §8), one definition for the
 * reminders and the organiser's list: a live ticket (not revoked) of a
 * registration that no occupying booking is bound to (`resource_bookings.admission_id`,
 * `held` or `confirmed`). A row claim holds its whole row, but the places
 * beyond the people stay unbound and a ticket's own seat is the one a holder
 * picks in it — so a row ticket's ticket is unpicked exactly when nothing is
 * bound to it. Read from Resources' own admission read model (ADR-0004); a
 * ticket exists only for a confirmed registration (no admission before the
 * money is booked, ADR-0071 point 3), which is why neither reader needs to ask
 * Registration whether it is.
 */
final class UnseatedTickets
{
    /**
     * @param  Builder<ResourceAdmission>  $query
     * @return Builder<ResourceAdmission>
     */
    public static function constrain(Builder $query): Builder
    {
        return $query
            ->where($query->qualifyColumn('state'), '!=', ResourceAdmission::STATE_REVOKED)
            ->whereNotExists(static fn (QueryBuilder $bookings): QueryBuilder => $bookings
                ->selectRaw('1')
                ->from('resource_bookings')
                ->whereColumn('resource_bookings.admission_id', 'resource_admissions.id')
                ->whereIn('resource_bookings.state', BookingState::occupyingValues()));
    }
}
