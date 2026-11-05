<?php

declare(strict_types=1);

namespace Konventix\Agenda\Providers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Event;
use Konventix\Agenda\Console\AnnounceItemsCommand;
use Konventix\Agenda\Data\NowNextCardData;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Events\AgendaItemPublished;
use Konventix\Agenda\Hub\NowNextCard;
use Konventix\Agenda\Listeners\Metrics\RecordAgendaMetrics;
use Konventix\Agenda\Listeners\ProjectEventSummary;
use Konventix\Agenda\Listeners\ProjectProgrammeCompetition;
use Konventix\Agenda\Metrics\AgendaMetrics;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\CompetitionEntry;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Agenda\Models\Location;
use Konventix\Agenda\Models\ProgrammeCompetition;
use Konventix\Agenda\Models\Track;
use Konventix\Agenda\Programme\InvalidateProgramme;
use Konventix\Agenda\Search\AgendaItemSearchSource;
use Konventix\Competition\Events\CompetitionAnnounced;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionEndProjected;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionRescheduled;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDaysChanged;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\EventStartUndone;
use Konventix\Event\Events\EventUnpublished;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Hub\HubCard;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Search\SearchRegistry;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class AgendaServiceProvider extends ModuleServiceProvider
{
    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'agenda';
    }

    public function boot(): void
    {
        parent::boot();

        $this->commands([AnnounceItemsCommand::class]);
        $this->registerMetrics();
    }

    /**
     * Agenda's one metric (ADR-0059, design §8), registered the way every
     * module registers its own: the catalogue entry here, the recorder in
     * `registerListeners()`. The host never learns this name — it asks the
     * catalogue.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...AgendaMetrics::definitions());
    }

    /**
     * ADR-0045, design §8: one starting point per brand, because there is
     * one capability. The person who composes the published programme —
     * items, tracks, places, and in half two the competition selection —
     * is one job, and `Permission` has exactly one case for it.
     *
     * The design says "granted to the Event Admin default role"; it is
     * granted here instead, and that is the same grant. A default role may
     * only carry its own module's capabilities (`DefaultRole::of()` refuses
     * anything else — ADR-0013, Platform may not name another module's
     * enum), Event ships no default role at all, and Platform's Brand Admin
     * is `everything` and therefore already holds `agenda.manage-agenda`.
     * What was missing was a grant an operator can hand to somebody who is
     * *not* the brand admin, which is this one.
     *
     * Materialized per brand by `permissions:sync` and on activation; a row
     * the operator has since edited is never rewritten.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of('agenda.programme-editor', 'Programme Editor', Permission::ManageAgenda),
        ];
    }

    /**
     * Agenda's read model of the five event facts the programme needs — the
     * slug the public URL resolves by, the name, the timezone every wall
     * clock is promised in (ADR-0027), the day set the switcher is built
     * from, and the lifecycle state that decides whether the public page
     * resolves at all. This module may not read Event's tables (ADR-0004),
     * so these projections are the only path by which any of it arrives.
     *
     * Deliberately **not** short-circuited on the Pennant gate, unlike a
     * listener that *does* something: a brand that switches Agenda on
     * halfway through planning must find its events already here, or every
     * programme editor would 404. `Konventix\Resources\Listeners\
     * ProjectEventWindow` makes the same call for the same reason.
     */
    protected function registerListeners(): void
    {
        // The cached public programme (0.24.2) follows every row it is built from.
        foreach ([AgendaItem::class, Track::class, Location::class, CompetitionEntry::class, ProgrammeCompetition::class, EventSummary::class] as $model) {
            $model::observe(InvalidateProgramme::class);
        }

        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSummary::class, 'handleDetailsUpdated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);
        Event::listen(EventDaysChanged::class, [ProjectEventSummary::class, 'handleDaysChanged']);

        // The event's own lifecycle, which decides whether the *public*
        // programme page resolves at all: a draft event's schedule must not
        // be reachable by guessing a slug. One handler, seven events —
        // each of them is a state rather than carrying one.
        Event::listen(EventAnnounced::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventPublished::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventUnpublished::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventStarted::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventStartUndone::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventConcluded::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventCancelled::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventArchived::class, [ProjectEventSummary::class, 'handleLifecycle']);

        // The programme's competition blocks (timetable design §4.5): a read
        // model of Competition's announced tournaments, projected here and
        // nowhere else. Ungated for the reason above — a brand switching
        // Agenda on after its tournaments were published must find them
        // selectable. `CompetitionAnnounced` is the backfill's restatement
        // (`competition:announce-competitions`) and only projections may
        // listen to it.
        Event::listen(CompetitionPublished::class, [ProjectProgrammeCompetition::class, 'handlePublished']);
        Event::listen(CompetitionRescheduled::class, [ProjectProgrammeCompetition::class, 'handleRescheduled']);
        Event::listen(CompetitionCancelled::class, [ProjectProgrammeCompetition::class, 'handleCancelled']);
        // A rename, a new slug or an event move of an announced competition
        // (#332): the block follows without the backfill.
        Event::listen(CompetitionDetailsChanged::class, [ProjectProgrammeCompetition::class, 'handleDetailsChanged']);
        Event::listen(CompetitionUnpublished::class, [ProjectProgrammeCompetition::class, 'handleUnpublished']);
        Event::listen(CompetitionAnnounced::class, [ProjectProgrammeCompetition::class, 'handleAnnounced']);

        // The projected end that closes the block (board design §8.3,
        // D-AGD-03 delivered): ungated with the rest of this listener.
        Event::listen(CompetitionEndProjected::class, [ProjectProgrammeCompetition::class, 'handleEndProjected']);

        // The counter behind the platform dashboard's "Programme items
        // published" (ADR-0059). No gate check: `AgendaItemPublished` is
        // this module's own event and cannot fire for a brand that has the
        // module off.
        Event::listen(AgendaItemPublished::class, [RecordAgendaMetrics::class, 'handleItemPublished']);
    }

    /**
     * The two questions a participant standing in a hall actually has
     * (design §6): what is running now, what starts next. Order 20, behind
     * Admission's ticket — the code the door scans is what somebody opens
     * the hub for first.
     *
     * No `permission`, and none is missing: the programme is public, so
     * there is no capability to hold. The card is on the hub rather than
     * merely on the public page because the hub is the page an admitted
     * participant already has open.
     *
     * `static fn`, and `NowNextCard` resolved inside it: the registry is a
     * singleton that outlives the request under Octane, and a closure
     * capturing `$this` would pin this provider — with its container — in
     * the worker's memory (`.ai/rules/providers.md`).
     */
    protected function registerHub(): void
    {
        $this->app->make(HubRegistry::class)->add(new HubCard(
            module: 'agenda',
            key: 'agenda.now-next',
            label: 'Now / Up next',
            component: 'agenda/hub/NowNextCard',
            payload: static fn (ActiveEventData $event, Authenticatable $user): NowNextCardData => app(NowNextCard::class)($event, $user),
            order: 20,
        ));
    }

    /**
     * Programme items in the console search (#677, D-SRC-09), read across events
     * through `BrandAgendaItemsQuery`.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new AgendaItemSearchSource);
    }

    /**
     * D-MCP-05 (ADR-0096): the programme editor's `/v1` endpoints as MCP tools
     * (#662). The three sets are whole-set replacements, so their tools are
     * `set_*` (not "update") and say so: a model that sends one track would
     * otherwise delete the others. They are `destructive` for that reason, and
     * so are the writes that cannot simply be set back (publish and cancel
     * announce, a delete is gone); creating an item is neither.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $whole = 'Replaces the whole set: send every %s that should exist, with its id to keep or rename it; ones not named are removed.';

        $tools->register(
            new McpToolSpec('list_agenda_tracks', 'agenda', 'api.v1.agenda.tracks.index', 'List the tracks (grid columns) of an event\'s programme'),
            new McpToolSpec('set_agenda_tracks', 'agenda', 'api.v1.agenda.tracks.replace', 'Replace the whole set of tracks of an event', sprintf($whole, 'track').' Items on a removed track stay, without a track.', true, true),
            new McpToolSpec('list_agenda_places', 'agenda', 'api.v1.agenda.places.index', 'List the places of an event\'s programme'),
            new McpToolSpec('set_agenda_places', 'agenda', 'api.v1.agenda.places.replace', 'Replace the whole set of places of an event', sprintf($whole, 'place').' Items in a removed place stay, without a place.', true, true),
            new McpToolSpec('get_agenda_competition_selection', 'agenda', 'api.v1.agenda.competition-selection.show', 'List the competitions the programme can show, with the current selection'),
            new McpToolSpec('set_agenda_competition_selection', 'agenda', 'api.v1.agenda.competition-selection.replace', 'Replace the whole competition selection of an event', 'Replaces the whole selection: send every competition to show; ones not named are deselected.', true, true),
            new McpToolSpec('list_agenda_items', 'agenda', 'api.v1.agenda.items.index', 'List the programme items of an event with their state'),
            new McpToolSpec('create_agenda_item', 'agenda', 'api.v1.agenda.items.store', 'Create a draft programme item', 'Times are ISO 8601 with an offset; one of startsAt and endsAt is required. A draft is not public until published.'),
            new McpToolSpec('update_agenda_item', 'agenda', 'api.v1.agenda.items.update', 'Change a programme item', 'Send every field again; a field left out is cleared.', true, true),
            new McpToolSpec('publish_agenda_item', 'agenda', 'api.v1.agenda.items.publish', 'Publish a programme item so it is on the public programme', null, true, true),
            new McpToolSpec('cancel_agenda_item', 'agenda', 'api.v1.agenda.items.cancel', 'Call a programme item off, with a reason', 'The item stays on the public programme, struck through.', true, true),
            new McpToolSpec('delete_agenda_item', 'agenda', 'api.v1.agenda.items.destroy', 'Delete a programme item that was never published', 'A published item is refused: cancel it instead.', true, true),
        );
    }
}
