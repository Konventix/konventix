<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Sponsoring\Actions\SyncEventSponsors;
use Konventix\Sponsoring\Data\EventSponsorSelectionInput;
use Konventix\Sponsoring\Data\EventSponsorsPageData;
use Konventix\Sponsoring\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Sponsoring\Queries\BrandSponsorsQuery;
use Konventix\Sponsoring\Queries\EventSponsorSelectionQuery;

/**
 * Event › Sponsors (event sponsors design §4, D-SPO-03): pick the event's
 * sponsors from its brand and order them; one save for both. Reached from
 * the event dashboard's "Sponsors" button (Event names the route, never
 * this module's code — ADR-0004). Dispatcher-only (ADR-0015, spec Part D):
 * the event comes from `EventSummariesQuery` (the capability check, then the
 * scope), the lists from their Queries, the save is `SyncEventSponsors`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class EventSponsorsController
{
    use ScopesToOperator;

    public function edit(string $event, ActionDispatcher $dispatcher, MediaLibrary $library): Response
    {
        $summary = $this->findEventSummary($dispatcher, $event);

        /** @var list<string> $selectedIds */
        $selectedIds = $dispatcher->query(EventSponsorSelectionQuery::class, $summary)
            ->pluck('sponsor_id')
            ->map(strval(...))
            ->all();

        $sponsors = $dispatcher->query(BrandSponsorsQuery::class, $summary->brand_id)->get();

        return Inertia::render('admin/sponsors/EventSponsors', [
            'page' => EventSponsorsPageData::of(
                $summary,
                app(ConsoleScope::class)->brandNames()[$summary->brand_id] ?? '—',
                $selectedIds,
                $sponsors,
                now(),
                $library,
            )->toArray(),
        ]);
    }

    public function update(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->findEventSummary($dispatcher, $event);

        $dispatcher->dispatch(SyncEventSponsors::class, $summary, EventSponsorSelectionInput::validateAndCreate($request->all())->sponsorIds);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sponsors saved.')]);

        return to_route('admin.events.sponsors.edit', $summary->event_id);
    }
}
