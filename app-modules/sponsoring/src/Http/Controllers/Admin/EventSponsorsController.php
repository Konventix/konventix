<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Sponsoring\Actions\SyncEventSponsors;
use Konventix\Sponsoring\Data\EventSponsorSelectionInput;
use Konventix\Sponsoring\Data\EventSponsorsPageData;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * Event › Sponsors (event sponsors design §4, D-SPO-03): pick the event's
 * sponsors from its brand and order them; one save for both. Reached from
 * the event dashboard's "Sponsors" button (Event names the route, never
 * this module's code — ADR-0004).
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class EventSponsorsController
{
    use ScopesToOperator;

    public function edit(string $event, MediaLibrary $library): Response
    {
        Gate::authorize(Permission::SelectEventSponsors->value);

        $summary = $this->findEventSummary($event);

        /** @var list<string> $selectedIds */
        $selectedIds = EventSponsor::withoutBrandScope()
            ->forBrand($summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->orderBy('position')
            ->pluck('sponsor_id')
            ->map(strval(...))
            ->all();

        $sponsors = Sponsor::withoutBrandScope()
            ->forBrand($summary->brand_id)
            ->orderBy('name')
            ->get();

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

    public function update(Request $request, string $event, SyncEventSponsors $syncEventSponsors): RedirectResponse
    {
        Gate::authorize(Permission::SelectEventSponsors->value);

        $summary = $this->findEventSummary($event);

        $syncEventSponsors->handle($summary, EventSponsorSelectionInput::validateAndCreate($request->all())->sponsorIds);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sponsors saved.')]);

        return to_route('admin.events.sponsors.edit', $summary->event_id);
    }
}
