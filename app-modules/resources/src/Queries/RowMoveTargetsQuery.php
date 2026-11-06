<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Support\FittingSeatRows;
use Konventix\Resources\Support\RowTicketsReader;
use Konventix\Resources\Support\SeatRace;

/**
 * The rows an organiser may move a row ticket to (ADR-0090, design §7.4, #739):
 * completely empty, open to the claim's categories, on a published plan of the
 * event, from the number of people upwards, smallest first-fit row first. The
 * same answer the move re-checks under the row's lock. `book-on-behalf`, like
 * the move; before this Query the console asked `can()` in its controller and
 * read through a service.
 *
 * Argument `[0]`: the claim the caller found through `SeatClaimsAdminQuery`;
 * its brand is narrowed to the console scope again. A claim that is not a row
 * ticket, or is released, has no targets. Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<SeatRow>
 */
final class RowMoveTargetsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::BookOnBehalf;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $claim = $arguments[0] ?? null;
        $none = SeatRow::withoutBrandScope()->whereRaw('false');

        if (! $claim instanceof ResourceClaim || $this->withinScope($actor, [$claim->brand_id]) === []) {
            return $none;
        }

        $window = ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id);

        if ($window === null || ! $claim->isRowClaim() || $claim->state === ClaimState::Released) {
            return $none;
        }

        [$min, $max] = app(RowTicketsReader::class)->targetRange($claim, SeatRace::ACTOR_OPERATOR);

        return app(FittingSeatRows::class)->emptyRowsQuery($claim->brand_id, $claim->event_id, $claim->resource_type_ids, $min, $max, $window)
            ->when($claim->state === ClaimState::Placed && $claim->seat_row_id !== null, fn (Builder $query) => $query->where('resource_seat_rows.id', '!=', $claim->seat_row_id));
    }
}
