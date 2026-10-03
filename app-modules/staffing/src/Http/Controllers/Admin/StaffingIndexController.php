<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\Team;
use Konventix\Staffing\Providers\StaffingServiceProvider;

/**
 * Operator console: the Staffing entry (design §4.5) — the events of the
 * console scope's Staffing brands, newest first, each with its team count
 * and published-shift count, linking to that event's roster board.
 *
 * Opens with the capability (403), then the scope: with the module off for
 * every brand in scope there is nothing to choose from, and the page answers
 * 404 like any other screen of a switched-off module — as the console's
 * "module not enabled" page (`ModuleInactiveInConsole`, #420).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class StaffingIndexController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    public function __invoke(Request $request, ConsoleScope $scope): Response
    {
        Gate::authorize(Permission::ViewRoster->value);

        $brandIds = $this->operatorBrandIds();
        throw_if($brandIds === [], new ModuleInactiveInConsole(StaffingServiceProvider::moduleName()));

        // D-SEL-01: the brand filter defaults from the console selection.
        // Events are what this list shows, so there is no event filter.
        $brand = $this->resolveBrandFilter($request);

        $summaries = EventSummary::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->when($brand !== null, fn ($query) => $query->forBrand($brand))
            ->orderByDesc('starts_at')
            ->get();

        $eventIds = $summaries->pluck('event_id')->all();

        /** @var array<string, int> $teams */
        $teams = Team::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->whereIn('event_id', $eventIds)
            ->selectRaw('event_id, count(*) as aggregate')
            ->groupBy('event_id')
            ->pluck('aggregate', 'event_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        // Published and still on: a cancelled shift is no longer one to fill.
        /** @var array<string, int> $shifts */
        $shifts = Shift::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->whereIn('event_id', $eventIds)
            ->whereNotNull('published_at')
            ->whereNull('cancelled_at')
            ->selectRaw('event_id, count(*) as aggregate')
            ->groupBy('event_id')
            ->pluck('aggregate', 'event_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        $brandNames = $scope->brandNames();

        return Inertia::render('admin/staffing/Index', [
            'events' => $summaries->map(fn (EventSummary $summary): array => [
                'eventId' => $summary->event_id,
                'name' => $summary->name,
                'startsAt' => $summary->starts_at?->toIso8601String(),
                'brandName' => $brandNames[$summary->brand_id] ?? null,
                'teams' => $teams[$summary->event_id] ?? 0,
                'shifts' => $shifts[$summary->event_id] ?? 0,
            ])->values()->all(),
            'brands' => $this->brandOptions(),
            'filters' => ['brand' => $brand],
        ]);
    }
}
