<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\Team;
use Konventix\Staffing\Providers\StaffingServiceProvider;
use Konventix\Staffing\Queries\AssignmentsQuery;
use Konventix\Staffing\Queries\EventSummaryQuery;
use Konventix\Staffing\Queries\ShiftRolesQuery;
use Konventix\Staffing\Queries\ShiftsQuery;
use Konventix\Staffing\Queries\TeamsQuery;

/**
 * Keeps Staffing's console to the admin host's own brands (ADR-0029, design
 * §5). A copy of Competition's concern plus Admission's event lookup, not an
 * import: a module never uses another module's non-event class (ADR-0004).
 *
 * Every row here is read through a finder Query (`view-roster`, ADR-0015
 * "Reads"; the controllers name no model), and every Query escapes
 * `BrandScope`, because the scope hardens to zero rows on the admin host —
 * which also means nothing *else* stops a console account that knows an event
 * ULID of a brand outside its reach from reading that roster. The Query is
 * handed the brands of the console scope (the event) or the one brand of the
 * already resolved event (every row below it), and the loaders pin the
 * event on top.
 *
 * A row outside the console scope answers **404, never 403**: the console
 * does not confirm that somebody else's event exists. The Query's capability
 * check stays first in every method, so an account without `view-roster`
 * reads 403 whatever it asks for; the write capability itself is the
 * Action's.
 *
 * **It is also the console's module gate** (ADR-0003). The admin host
 * resolves no brand, so `ensure-module:staffing` cannot be route middleware
 * here; a brand with `staffing` switched off counts as a stranger's.
 */
trait ScopesToOperator
{
    /**
     * The event of the route as Staffing knows it, read through
     * `EventSummaryQuery`: 404 when the event is outside the console scope or
     * this module has no summary of it, the console's "module not enabled"
     * page when its brand has Staffing off (`ensureOperatorOwns()`).
     */
    private function resolveEventSummary(ActionDispatcher $dispatcher, string $event): EventSummary
    {
        $summary = $dispatcher->query(EventSummaryQuery::class, app(ConsoleScope::class)->brandIds())
            ->where('event_id', $event)
            ->first();

        abort_if($summary === null, 404);

        $this->ensureOperatorOwns($summary->brand_id);

        return $summary;
    }

    /**
     * A team of this event, or 404: pinned to the event's brand and event, so
     * a ULID of another event — the same brand's included — never resolves.
     */
    private function resolveTeam(ActionDispatcher $dispatcher, EventSummary $summary, string $team): Team
    {
        return $dispatcher->query(TeamsQuery::class, [$summary->brand_id])
            ->where('event_id', $summary->event_id)
            ->findOrFail($team);
    }

    private function resolveShift(ActionDispatcher $dispatcher, EventSummary $summary, string $shift): Shift
    {
        return $dispatcher->query(ShiftsQuery::class, [$summary->brand_id])
            ->where('event_id', $summary->event_id)
            ->findOrFail($shift);
    }

    /**
     * Roles and assignments carry no `event_id`; the event is pinned through
     * its shifts.
     */
    private function resolveShiftRole(ActionDispatcher $dispatcher, EventSummary $summary, string $role): ShiftRole
    {
        return $dispatcher->query(ShiftRolesQuery::class, [$summary->brand_id])
            ->whereIn('shift_id', $this->eventShiftIdsFor($dispatcher, $summary))
            ->findOrFail($role);
    }

    private function resolveAssignment(ActionDispatcher $dispatcher, EventSummary $summary, string $assignment): Assignment
    {
        return $dispatcher->query(AssignmentsQuery::class, [$summary->brand_id])
            ->whereIn('shift_id', $this->eventShiftIdsFor($dispatcher, $summary))
            ->findOrFail($assignment);
    }

    /**
     * @return Builder<Shift>
     */
    private function eventShiftIdsFor(ActionDispatcher $dispatcher, EventSummary $summary): Builder
    {
        return $dispatcher->query(ShiftsQuery::class, [$summary->brand_id])
            ->where('event_id', $summary->event_id)
            ->select('id');
    }

    /**
     * 404 unless the brand is one this console user may see (#163) and runs
     * Staffing.
     */
    private function ensureOperatorOwns(string $brandId): void
    {
        if (in_array($brandId, $this->operatorBrandIds(), true)) {
            return;
        }

        // A brand this console user may see, with the module off: say so
        // (#420). Any other brand stays a plain 404 — no existence leak.
        throw_if(app(ConsoleScope::class)->allows($brandId), new ModuleInactiveInConsole(StaffingServiceProvider::moduleName()));

        abort(404);
    }

    /**
     * The brands this console user may see (`ConsoleScope`) that have
     * `staffing` switched on, asked per brand through `isActiveForBrand()`,
     * which never touches the ambient brand context.
     *
     * Asked afresh on every call and never kept on `$this`: a controller
     * instance can outlive its request under Octane.
     *
     * @return list<string>
     */
    private function operatorBrandIds(): array
    {
        $gate = app(ModuleGate::class);

        return array_values(array_filter(
            app(ConsoleScope::class)->brandIds(),
            static fn (string $brandId): bool => $gate->isActiveForBrand(StaffingServiceProvider::moduleName(), $brandId),
        ));
    }
}
