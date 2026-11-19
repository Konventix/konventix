<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Staffing\Data\StaffingEventCardData;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Providers\StaffingServiceProvider;
use Konventix\Staffing\Queries\StaffingEventsQuery;

/**
 * Operator console: the Staffing entry (design §4.5) — the events of the
 * console scope's Staffing brands, newest first, each with its team count
 * and published-shift count, linking to that event's roster board.
 *
 * Reads through `StaffingEventsQuery`, which is also the capability check
 * (403) and what the navigation entry names. Then the scope: with the module
 * off for every brand in scope there is nothing to choose from, and the page
 * answers like any other screen of a switched-off module — the console's
 * "module not enabled" page (`ModuleInactiveInConsole`, #420).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class StaffingIndexController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    public function __invoke(Request $request, ConsoleScope $scope, ActionDispatcher $dispatcher): Response|RedirectResponse
    {
        $brandIds = $this->operatorBrandIds();
        // The Query first: it is the capability check, so a person without it
        // is told 403 before the module's "not enabled" page.
        $events = $dispatcher->query(StaffingEventsQuery::class, $brandIds);
        throw_if($brandIds === [], new ModuleInactiveInConsole(StaffingServiceProvider::moduleName()));

        // An event picked in the console's global selector opens directly,
        // like the other event pages. The chooser stays reachable through an
        // explicit `brand`/`event` query, and is the fallback when nothing is
        // selected or the selected event is not one of the scope's.
        $selected = app(ConsoleSelection::class)->eventId();

        if ($selected !== null && ! $request->hasAny(['brand', 'event']) && (clone $events)->where('event_id', $selected)->exists()) {
            return redirect()->route('admin.events.staffing.index', ['event' => $selected]);
        }

        // D-SEL-01: the brand filter defaults from the console selection.
        // Events are what this list shows, so there is no event filter.
        $brand = $this->resolveBrandFilter($request);

        $summaries = $events
            ->when($brand !== null, fn ($query) => $query->forBrand($brand))
            ->get();

        $brandNames = $scope->brandNames();

        return Inertia::render('admin/staffing/Index', [
            'events' => StaffingEventCardData::ofSummaries($summaries, $brandNames),
            'brands' => $this->brandOptions(),
            'filters' => ['brand' => $brand],
        ]);
    }
}
