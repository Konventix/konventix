<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\Team;

/**
 * Operator console: the Staffing entry (design §4.5) — the events of the
 * console scope's Staffing brands, newest first, each with its team count
 * and published-shift count, linking to that event's roster board.
 *
 * Opens with the capability (403), then the scope: with the module off for
 * every brand in scope there is nothing to choose from, and the page answers
 * 404 like any other screen of a switched-off module.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class StaffingIndexController
{
    use ScopesToOperator;

    public function __invoke(ConsoleScope $scope): Response
    {
        Gate::authorize(Permission::ViewRoster->value);

        $brandIds = $this->operatorBrandIds();
        abort_if($brandIds === [], 404);

        $summaries = EventSummary::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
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
        ]);
    }
}
