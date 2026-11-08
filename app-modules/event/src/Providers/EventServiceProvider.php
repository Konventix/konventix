<?php

declare(strict_types=1);

namespace Konventix\Event\Providers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as ViewContract;
use Konventix\Event\Actions\SaveLppsBrandSettings;
use Konventix\Event\Blocks\CountdownBlock;
use Konventix\Event\Blocks\EventHeroBlock;
use Konventix\Event\Console\ReplayEventDetailsCommand;
use Konventix\Event\Dashboard\EventsTimeline;
use Konventix\Event\Data\LppsBrandSettingsData;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Metrics\EventMetrics;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventDay;
use Konventix\Event\Models\EventVenue;
use Konventix\Event\Models\LppsBrandSettings;
use Konventix\Event\Models\Venue;
use Konventix\Event\Publishing\LppsSwitch;
use Konventix\Event\Queries\EventsAdminQuery;
use Konventix\Event\Queries\VenuesAdminQuery;
use Konventix\Event\Search\EventSearchSource;
use Konventix\Event\Search\VenueSearchSource;
use Konventix\Event\Targets\EventTargetProvider;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Features\BrandSettingsCard;
use Konventix\Platform\Features\BrandSettingsCardRegistry;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Operators\BumpsConsoleShellOnWrite;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Platform\Targets\TargetDirectory;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class EventServiceProvider extends ModuleServiceProvider
{
    /**
     * Kernel module: always active for every brand, never gated.
     */
    protected bool $gateable = false;

    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'event';
    }

    /**
     * Registered explicitly: modular discovers nothing under a module's
     * `src/Console`, and a replay command that silently failed to register
     * would look like "nothing to backfill". Registered outside the console
     * too: the token API's backfill route (RunBackfill) runs it from a web worker.
     */
    public function boot(): void
    {
        parent::boot();

        $this->registerMetrics();
        $this->rebindEventTimeline();
        $this->shareDiscoveryLink();

        $this->commands([ReplayEventDetailsCommand::class]);
    }

    /**
     * The LAN Party Publishing discovery link (D-PUB-02, #757): while the
     * brand has LPPS on, its pages carry
     * `<link rel="alternate" type="application/json" href="/.well-known/lan-party.json">`
     * in the head, so a directory crawler that finds any page finds the
     * document. Shared as the generic `headLinks` the root template prints; the
     * answer is the cached switch (`LppsSwitch`), and the closure resolves its
     * services per call, never capturing them (Octane).
     */
    private function shareDiscoveryLink(): void
    {
        View::composer('app', static function (ViewContract $view): void {
            $brand = app(BrandContext::class)->current();

            if ($brand === null || ! app(LppsSwitch::class)->enabled((string) $brand->getKey())) {
                return;
            }

            $view->with('headLinks', [
                ...($view->getData()['headLinks'] ?? []),
                [
                    'rel' => 'alternate',
                    'type' => 'application/json',
                    'href' => '/.well-known/lan-party.json',
                    'title' => 'LAN Party',
                ],
            ]);
        });
    }

    /**
     * The brand's LAN directory settings (D-PUB-02, #757): the LPPS switch and
     * the Steam and Discord links, a card on the brand edit page shown only to
     * a viewer who may save it (`platform.manage-brands`, inside the console
     * scope).
     */
    protected function registerBrandSettingsCards(): void
    {
        $this->app->make(BrandSettingsCardRegistry::class)->register(
            new BrandSettingsCard(
                component: 'event/admin/LppsBrandSettingsCard',
                props: static function (Brand $brand): ?array {
                    if (! app(ActionDispatcher::class)->can(SaveLppsBrandSettings::class, $brand)) {
                        return null;
                    }

                    return [
                        'brandId' => $brand->getKey(),
                        'settings' => LppsBrandSettingsData::ofRow(LppsBrandSettings::forBrand((string) $brand->getKey()))->toArray(),
                    ];
                },
            ),
        );
    }

    /**
     * Platform binds an `EventTimeline` that knows no events so the
     * dashboard can ask "which event is next?" without importing this
     * module (ADR-0015 step 2 R10); the answer is this module's, so it
     * rebinds it. Done once the application has booted: providers register
     * in package order — event before platform — so a bind made while
     * registering or booting would be overwritten by Platform's default.
     * Resolved per request (`bind`, not `singleton`): the reader holds no state.
     */
    private function rebindEventTimeline(): void
    {
        $this->app->booted(fn () => $this->app->bind(EventTimeline::class, EventsTimeline::class));
    }

    /**
     * Event's console-dashboard card (#525, addendum §4): the next event's
     * name, dates in the brand's zone and days to start (or "running"), live.
     * Event is not gateable, so the capability is the only filter: the page
     * offers the card to whoever may run `EventsAdminQuery`
     * (`event.view-events`).
     */
    protected function registerDashboardCards(DashboardCards $cards): void
    {
        $cards->add(new DashboardCard(
            key: 'event.next',
            module: 'event',
            zone: DashboardCard::ZONE_NEXT_EVENT,
            component: 'event/dashboard/NextEventCard',
            endpoint: 'admin.dashboard.event.next',
            query: EventsAdminQuery::class,
            order: 10,
        ));
    }

    /**
     * The landing page's event-wide parts live in the `event:{id}` cache
     * scope (0.24.2). Every write to a row they read moves that scope after
     * commit: the event, its days, a venue (for each event it is assigned
     * to) and the event↔venue pivot. Closures, not observer objects: the
     * container resolves observers. A creation is its own hook (`saved`
     * sees no changes on an insert) and a save that changed nothing bumps
     * nothing.
     */
    protected function registerListeners(): void
    {
        $bump = static function (string $brandId, array $eventIds): void {
            $cache = app(BrandCache::class);

            foreach (array_unique($eventIds) as $eventId) {
                $cache->bumpScopeAfterCommit($brandId, 'event:'.$eventId);
            }
        };

        Event::observe(BumpsConsoleShellOnWrite::class);

        foreach ([Event::class => 'id', EventDay::class => 'event_id'] as $model => $column) {
            $ids = static fn (Model $row): array => [(string) ($column === 'id' ? $row->getKey() : $row->getAttribute($column))];

            $model::created(static fn (Model $row) => $bump((string) $row->getAttribute('brand_id'), $ids($row)));
            $model::saved(static function (Model $row) use ($bump, $ids): void {
                if ($row->wasChanged()) {
                    $bump((string) $row->getAttribute('brand_id'), $ids($row));
                }
            });
            $model::deleted(static fn (Model $row) => $bump((string) $row->getAttribute('brand_id'), $ids($row)));
        }

        $venueEvents = static fn (Model $venue): array => DB::table('event_venues')
            ->where('venue_id', $venue->getKey())
            ->pluck('event_id')
            ->map(strval(...))
            ->all();

        Venue::saved(static function (Model $venue) use ($bump, $venueEvents): void {
            if ($venue->wasChanged()) {
                $bump((string) $venue->getAttribute('brand_id'), $venueEvents($venue));
            }
        });
        // Deleting a venue cascades its pivot rows before `deleted` fires.
        Venue::deleting(static fn (Model $venue) => $bump((string) $venue->getAttribute('brand_id'), $venueEvents($venue)));

        $pivot = static function (Model $row) use ($bump): void {
            $bump((string) $row->getAttribute('brand_id'), [(string) $row->getAttribute('event_id')]);
        };

        EventVenue::created($pivot);
        EventVenue::saved(static function (Model $row) use ($pivot): void {
            if ($row->wasChanged()) {
                $pivot($row);
            }
        });
        EventVenue::deleted($pivot);
    }

    /**
     * Event's one metric (ADR-0059, design §9): the public calendar
     * download counter. The host never learns this exists.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...EventMetrics::definitions());
    }

    /**
     * Event's static-page block types (ADR-0003's cross-module proof: a
     * module contributes to Platform's block registry through the same
     * `registerBlockTypes()` hook Platform's own `text`/`hero`/`cards`
     * blocks use, without Platform knowing Event exists).
     */
    protected function registerBlockTypes(): void
    {
        $registry = $this->app->make(BlockRegistry::class);

        $registry->register(new EventHeroBlock);
        $registry->register(new CountdownBlock);
    }

    /**
     * Two shells, one registry (ADR-0029): the brand topbar gets the public
     * event list, the operator console gets event and venue management. The
     * brand entry carries no `permission` because the list it points at is
     * public — a visitor with no account must see it.
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'event',
                label: 'Events',
                url: '/events',
                icon: 'calendar',
                order: 10,
                area: NavigationItem::AREA_BRAND,
            ),
            new NavigationItem(
                module: 'event',
                label: 'Events',
                url: '/admin/events',
                icon: 'calendar',
                order: 15,
                query: EventsAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'e',
            ),
            new NavigationItem(
                module: 'event',
                label: 'Venues',
                url: '/admin/venues',
                icon: 'map-pin',
                order: 16,
                query: VenuesAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'v',
            ),
        );
    }

    /**
     * Events and venues in the console search (#677, ADR-0099), each read
     * through the Query of its own list.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new EventSearchSource);
        $registry->add(new VenueSearchSource);
    }

    /**
     * Spec §7: the landing page has no action button today, so this is the
     * first entry `event.landing` carries. Styled after the seat picker's
     * primary-action link in Resources (`SeatSummarySlot.vue`'s "Choose
     * your seat"), so a visitor sees one consistent button treatment
     * across both public and account-page surfaces. No `feature:` gate:
     * Event is Kernel (`$gateable = false` above), never switched off.
     */
    protected function registerSlots(): void
    {
        $slots = $this->app->make(SlotRegistry::class);

        $slots->add(
            slot: 'event.landing',
            module: 'event',
            component: 'event/CalendarLink',
            props: static fn (array $context): array => [
                'eventSlug' => $context['eventSlug'],
            ],
            // After Registration's offers (order: 10, RegistrationServiceProvider)
            // — "add to calendar" is a secondary action once a visitor has
            // seen what is on sale, not the page's first call to action.
            order: 20,
        );
    }

    /**
     * The console's event selector (slice 18). Unarchived events only —
     * archived means put away — newest first, so the event an operator is
     * working on is at the top.
     */
    protected function registerConsoleEventSources(): void
    {
        $sources = $this->app->make(ConsoleEventSources::class);

        // Under an operator (the admin host) the list is bounded to that
        // operator's brands, as the running source below is: the console
        // shell caches it per operator, and no other tenant's rows may sit
        // in that entry.
        $sources->add(
            static fn (?string $brandId): array => array_values(
                Event::withoutBrandScope()
                    ->whereNull('archived_at')
                    ->when(
                        app(OperatorContext::class)->current() !== null,
                        fn (Builder $query) => $query->whereIn(
                            'brand_id',
                            Brand::query()->where('operator_id', app(OperatorContext::class)->id())->select('id'),
                        ),
                    )
                    ->when($brandId !== null, fn (Builder $query) => $query->forBrand($brandId))
                    ->orderByDesc('starts_at')
                    ->get(['id', 'name', 'brand_id'])
                    ->map(fn (Event $event): array => [
                        'id' => (string) $event->getKey(),
                        'name' => $event->name,
                        'brandId' => (string) $event->brand_id,
                    ])
                    ->all(),
            ),
        );

        // The console header's live pill (#342): every event in `running`
        // state, restricted to the admin host's own operator — Platform
        // hands this closure `null` for "every one of the operator's
        // brands" (HandleInertiaRequests::consoleSelection()), and unlike
        // the selector above there is no ambient brand-scoped session pick
        // to lean on, so the operator's own brand ids are read here
        // explicitly, the same escape hatch `ScopesToOperator` traits use
        // in other modules' console controllers. No operator resolved (a
        // request that never reached the admin host) answers nothing
        // rather than every brand's running events.
        $sources->addRunning(
            static function (?string $brandId): array {
                $operator = app(OperatorContext::class)->current();

                if ($operator === null) {
                    return [];
                }

                $operatorBrandIds = Brand::query()->where('operator_id', $operator->getKey())->pluck('id');

                return array_values(
                    Event::withoutBrandScope()
                        ->where('state', EventLifecycleState::Running)
                        ->whereIn('brand_id', $operatorBrandIds)
                        ->when($brandId !== null, fn (Builder $query) => $query->forBrand($brandId))
                        ->orderByDesc('starts_at')
                        ->get(['id', 'name', 'brand_id', 'slug'])
                        ->map(fn (Event $event): array => [
                            'id' => (string) $event->getKey(),
                            'name' => $event->name,
                            'brandId' => (string) $event->brand_id,
                            'slug' => $event->slug,
                        ])
                        ->all(),
                );
            },
        );
    }

    /**
     * The `event` kind of Platform's target registry (ADR-0066 §7.3,
     * D-CPL-11) — the same boot-time contribution pattern as the console
     * event source above, for a different registry. Event owns the rows;
     * whoever needs one named asks Platform, never this module.
     */
    protected function registerTargetProviders(): void
    {
        $this->app->make(TargetDirectory::class)->register(new EventTargetProvider);
    }

    /**
     * D-MCP-05 (ADR-0096): this module's `/v1` endpoints as MCP tools. Each line
     * is a decision about one endpoint — its name, and whether calling it is
     * destructive or idempotent (the hints a client shows its user).
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_events', 'event', 'api.v1.events.index', 'List events'),
            new McpToolSpec('get_event', 'event', 'api.v1.events.show', 'Show an event'),
            new McpToolSpec('assign_event_venue', 'event', 'api.v1.events.venues', 'Assign a venue to an event', null, true, true),
            new McpToolSpec('import_events', 'event', 'api.v1.imports.events', 'Import events', null, true, true),
            new McpToolSpec('create_venue', 'event', 'api.v1.venues.store', 'Create a venue, or update the one with the same slug', null, true, true),
            new McpToolSpec('create_event', 'event', 'api.v1.events.store', 'Create an event as a draft', 'startsAt and endsAt are wall clock in `timezone`, like 2026-11-20 18:00.'),
            new McpToolSpec('update_event', 'event', 'api.v1.events.update', 'Change an event\'s details', 'Send every field again; `days` is kept when left out.', true, true),
            new McpToolSpec('get_event_hub', 'event', 'api.v1.events.hub.show', 'Show an event\'s live hub layout'),
            new McpToolSpec('set_event_hub', 'event', 'api.v1.events.hub.update', 'Replace an event\'s live hub layout', null, true, true),
            new McpToolSpec('unassign_event_venue', 'event', 'api.v1.events.venues.destroy', 'Take a venue off an event', null, true, true),
            new McpToolSpec('announce_event', 'event', 'api.v1.events.announce', 'Announce a draft event', 'Opens the event page. No mail. Cannot go back to draft.', true, true),
            new McpToolSpec('publish_event', 'event', 'api.v1.events.publish', 'Publish an event', 'Opens programme and tournament pages. No mail.', true, true),
            new McpToolSpec('unpublish_event', 'event', 'api.v1.events.unpublish', 'Take a published event back to announced', null, true, true),
            new McpToolSpec('start_event', 'event', 'api.v1.events.start', 'Start a published event', 'Answers a warning when it begins more than a day away. No mail.', true, true),
            new McpToolSpec('undo_start_event', 'event', 'api.v1.events.undo-start', 'Take a start back: running goes back to published', 'Check-ins stay.', true, true),
        );

        // D-V1-18: one-way and unchecked by any dialog, so API only, with the event's name in the body.
        $tools->exempt('api.v1.events.conclude', 'One-way: needs the event\'s name in the body, API only.');
        $tools->exempt('api.v1.events.cancel', 'One-way: needs the event\'s name and a reason code, API only.');
        $tools->exempt('api.v1.events.archive', 'One-way: needs the event\'s name in the body, API only.');
        $tools->exempt('api.v1.venues.update', 'create_venue already updates a venue by its slug.');
    }
}
