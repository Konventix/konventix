<?php

declare(strict_types=1);

namespace Konventix\Agenda\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Agenda\Actions\CancelAgendaItem;
use Konventix\Agenda\Actions\DeleteAgendaItem;
use Konventix\Agenda\Actions\PublishAgendaItem;
use Konventix\Agenda\Actions\SaveAgendaItem;
use Konventix\Agenda\Actions\SaveCompetitionSelection;
use Konventix\Agenda\Actions\SaveLocations;
use Konventix\Agenda\Actions\SaveTracks;
use Konventix\Agenda\Data\AgendaItemData;
use Konventix\Agenda\Data\CompetitionEntryData;
use Konventix\Agenda\Data\CompetitionSelectionRowData;
use Konventix\Agenda\Data\LocationData;
use Konventix\Agenda\Data\TrackData;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Agenda\Models\Location;
use Konventix\Agenda\Models\Track;
use Konventix\Agenda\Queries\AgendaItemsQuery;
use Konventix\Agenda\Queries\CompetitionEntriesQuery;
use Konventix\Agenda\Queries\EventSummariesQuery;
use Konventix\Agenda\Queries\LocationsQuery;
use Konventix\Agenda\Queries\ProgrammeCompetitionsQuery;
use Konventix\Agenda\Queries\TracksQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the programme editor (design §6, ADR-0029).
 *
 * Dispatcher-only (ADR-0015, spec Part D): every read is a Query
 * (`EventSummariesQuery` first — it is the capability check, the scope and
 * the event lookup in one), every write an Action whose capability and row
 * rule the dispatcher checks. One capability covers items, tracks and places
 * (design §8). Nothing here checks a gate or names a model's query builder —
 * `tests/AuthorizationArchitectureTest.php` reads this file for exactly that.
 *
 * The module gate cannot be route middleware, because the admin host
 * resolves no brand to gate on: `summary()` asks
 * `ModuleGate::isActiveForBrand()` with the event's own brand (ADR-0003).
 *
 * The event is a **string id, not a bound model** — Agenda may not import
 * Event's Eloquent model (ADR-0004); it is resolved against this module's own
 * read model. Writes are one Action each; tracks and places are saved as
 * whole sets by the page's single form, items one at a time because
 * publishing and calling one off are separate acts with separate
 * announcements behind them (design §7).
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class AgendaAdminController
{
    public function edit(string $event, ActionDispatcher $dispatcher): Response
    {
        $summary = $this->summary($dispatcher, $event);

        return Inertia::render('admin/agenda/Edit', [
            'event' => [
                'id' => $summary->event_id,
                'name' => $summary->name,
                'slug' => $summary->slug,
                'timezone' => $summary->eventTimezone(),
            ],
            'tracks' => array_map(
                static fn (Track $track): array => TrackData::fromModel($track)->toArray(),
                $dispatcher->query(TracksQuery::class, $summary)->get()->all(),
            ),
            'locations' => array_map(
                static fn (Location $location): array => LocationData::fromModel($location)->toArray(),
                $dispatcher->query(LocationsQuery::class, $summary)->get()->all(),
            ),
            // The raw rows, not the grid: the editor edits items, and
            // `ProgrammeBuilder`'s output is a rendering of published ones.
            // `state` and `cancelledReason` ride along because the two
            // buttons per row need them and `AgendaItemData` deliberately
            // carries neither (see its docblock).
            'items' => $dispatcher->query(AgendaItemsQuery::class, $summary)->get()->map(static fn (AgendaItem $item): array => [
                ...AgendaItemData::fromModel($item)->toArray(),
                'state' => $item->state->value,
                'cancelledReason' => $item->cancelled_reason,
            ])->all(),
            'days' => $summary->programmeDays(),
            // The event's competitions and the organizer's pick of them
            // (design §4.5, D-AGD-02), withdrawn selections included — see
            // `CompetitionSelectionRowData`.
            'competitions' => array_map(
                static fn (CompetitionSelectionRowData $row): array => $row->toArray(),
                CompetitionSelectionRowData::ofRows(
                    $dispatcher->query(CompetitionEntriesQuery::class, $summary)->get(),
                    $dispatcher->query(ProgrammeCompetitionsQuery::class, $summary)->get(),
                ),
            ),
        ]);
    }

    /**
     * The grid's columns and the event's places, both as complete sets:
     * `SaveTracks`/`SaveLocations` take the whole desired state and derive
     * the creates, renames and deletions from it.
     */
    public function update(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->summary($dispatcher, $event);

        // The per-row rules come from the Data classes themselves (ADR-0009)
        // rather than being restated here; prefixing them is what keeps the
        // error keys indexed, so the editor can show the failure on the row
        // it belongs to.
        $rules = [
            'tracks' => ['present', 'array'],
            'locations' => ['present', 'array'],
        ];

        foreach (TrackData::rules() as $field => $rule) {
            $rules["tracks.*.{$field}"] = $rule;
        }

        foreach (LocationData::rules() as $field => $rule) {
            $rules["locations.*.{$field}"] = $rule;
        }

        $validated = $request->validate($rules);

        $dispatcher->dispatch(SaveTracks::class, $summary->event_id, $summary->brand_id, array_map(
            static fn (array $track): TrackData => TrackData::from($track),
            array_values((array) ($validated['tracks'] ?? [])),
        ));

        $dispatcher->dispatch(SaveLocations::class, $summary->event_id, $summary->brand_id, array_map(
            static fn (array $location): LocationData => LocationData::from($location),
            array_values((array) ($validated['locations'] ?? [])),
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Programme saved.')]);

        return to_route('admin.events.agenda.edit', $summary->event_id);
    }

    /**
     * Which of the event's competitions the programme shows, under which
     * track and in what order (design §4.5, D-AGD-02) — a whole set, like
     * tracks and places, but its own form and endpoint: a refused competition
     * must not cost the operator a track rename. The rules are
     * `CompetitionEntryData`'s lifted onto `competitions.*.`; whether the ids
     * belong to *this* event is the Action's check, keyed the same way.
     */
    public function updateCompetitions(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->summary($dispatcher, $event);

        $rules = [
            'competitions' => ['present', 'array'],
        ];

        foreach (CompetitionEntryData::rules() as $field => $rule) {
            $rules["competitions.*.{$field}"] = $rule;
        }

        $validated = $request->validate($rules);

        $dispatcher->dispatch(SaveCompetitionSelection::class, $summary->event_id, $summary->brand_id, array_map(
            static fn (array $entry): CompetitionEntryData => CompetitionEntryData::from($entry),
            array_values((array) ($validated['competitions'] ?? [])),
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Competition selection saved.')]);

        return to_route('admin.events.agenda.edit', $summary->event_id);
    }

    public function storeItem(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->summary($dispatcher, $event);

        $dispatcher->dispatch(
            SaveAgendaItem::class,
            $summary->event_id,
            $summary->brand_id,
            AgendaItemData::validateAndCreate($request->all()),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Item added.')]);

        return to_route('admin.events.agenda.edit', $summary->event_id);
    }

    public function updateItem(Request $request, string $event, string $item, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->summary($dispatcher, $event);

        $dispatcher->dispatch(
            SaveAgendaItem::class,
            $summary->event_id,
            $summary->brand_id,
            AgendaItemData::validateAndCreate($request->all()),
            $this->item($dispatcher, $summary, $item),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Item saved.')]);

        return to_route('admin.events.agenda.edit', $summary->event_id);
    }

    /**
     * Publishing is its own endpoint rather than a `state` field on the item
     * form, because it is the moment `AgendaItemPublished` is announced — and
     * a form field that could set it would announce nothing (see
     * `AgendaItemData`).
     */
    public function publishItem(string $event, string $item, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->summary($dispatcher, $event);

        $dispatcher->dispatch(PublishAgendaItem::class, $this->item($dispatcher, $summary, $item));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Item published.')]);

        return to_route('admin.events.agenda.edit', $summary->event_id);
    }

    /**
     * D-AGD-08: calling an item off keeps it on the public page, struck
     * through and carrying the reason — which is why the reason is a field
     * here and not an afterthought.
     */
    public function cancelItem(Request $request, string $event, string $item, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->summary($dispatcher, $event);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        $reason = $validated['reason'] ?? null;

        $dispatcher->dispatch(CancelAgendaItem::class, $this->item($dispatcher, $summary, $item), is_string($reason) ? $reason : null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Item cancelled.')]);

        return to_route('admin.events.agenda.edit', $summary->event_id);
    }

    /**
     * Deleting is for the item that should never have been there; an item
     * somebody has already seen is *cancelled*. `DeleteAgendaItem` refuses a
     * published item on the `item` error key this page reads.
     */
    public function destroyItem(string $event, string $item, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->summary($dispatcher, $event);

        $dispatcher->dispatch(DeleteAgendaItem::class, $this->item($dispatcher, $summary, $item));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Item removed.')]);

        return to_route('admin.events.agenda.edit', $summary->event_id);
    }

    /**
     * The event as this module knows it, or a 404 — for an event nobody
     * projected, for one on a brand this console user may not see (the Query
     * is narrowed to the console scope, #163), and for one whose brand has
     * Agenda switched off (the console's "module not enabled" page, #420).
     * The Query is asked first: a person without the capability is told 403,
     * not 404.
     */
    private function summary(ActionDispatcher $dispatcher, string $event): EventSummary
    {
        /** @var EventSummary|null $summary */
        $summary = $dispatcher->query(EventSummariesQuery::class, app(ConsoleScope::class)->brandIds())
            ->where('event_id', $event)
            ->first();

        abort_if($summary === null, 404);

        throw_unless(
            app(ModuleGate::class)->isActiveForBrand('agenda', $summary->brand_id),
            new ModuleInactiveInConsole('agenda'),
        );

        return $summary;
    }

    /**
     * Scoped to this event *and* this brand by the Query: an id from another
     * event is not this editor's to publish, cancel or delete.
     */
    private function item(ActionDispatcher $dispatcher, EventSummary $summary, string $item): AgendaItem
    {
        /** @var AgendaItem */
        return $dispatcher->query(AgendaItemsQuery::class, $summary)->findOrFail($item);
    }
}
