<?php

declare(strict_types=1);

namespace Konventix\GameOps\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Community\Events\CompetitionRoomMessagePosted;
use Konventix\Community\Events\MatchRoomMessagePosted;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\EventStartUndone;
use Konventix\Event\Events\EventUnpublished;
use Konventix\GameOps\Console\AnnounceCatalogueCommand;
use Konventix\GameOps\Console\AssertCs2LogAddressesCommand;
use Konventix\GameOps\Console\LeadTickCommand;
use Konventix\GameOps\Console\PollServerStatusCommand;
use Konventix\GameOps\Console\PruneMinecraftChatCommand;
use Konventix\GameOps\Console\ReconcileCommand;
use Konventix\GameOps\Console\ResyncCommand;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\GameChatReceived;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\GameOps\Gdpr\PlayerAccountsExporter;
use Konventix\GameOps\Http\GameOpsWebhookThrottle;
use Konventix\GameOps\Http\Middleware\RecordGameOpsWebhookMetrics;
use Konventix\GameOps\Listeners\CancelSessionOnMatchCancelled;
use Konventix\GameOps\Listeners\EndSessionOnMatchFinished;
use Konventix\GameOps\Listeners\ForgetPlayerAccounts;
use Konventix\GameOps\Listeners\ForgetSessionMembers;
use Konventix\GameOps\Listeners\Metrics\RecordGameOpsMetrics;
use Konventix\GameOps\Listeners\Metrics\RecordProviderCalls;
use Konventix\GameOps\Listeners\MoveGameOpsDataOnAccountsMerged;
use Konventix\GameOps\Listeners\ProjectEventSummary;
use Konventix\GameOps\Listeners\ProjectPlayerAccount;
use Konventix\GameOps\Listeners\RecordMatchChatOnServer;
use Konventix\GameOps\Listeners\RelayCompetitionRoomMessageToMinecraft;
use Konventix\GameOps\Listeners\RelayRoomMessageToServer;
use Konventix\GameOps\Listeners\UpsertSessionOnMatchScheduled;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Matches\Tmt2\Tmt2MatchHandler;
use Konventix\GameOps\Metrics\GameOpsGauges;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\GameOps\Queries\ConnectionsQuery;
use Konventix\GameOps\Queries\EventServersQuery;
use Konventix\GameOps\Queries\GamesQuery;
use Konventix\GameOps\Queries\SessionsQuery;
use Konventix\GameOps\Queries\StaticServersQuery;
use Konventix\GameOps\Search\GameSearchSource;
use Konventix\GameOps\Search\ServerSearchSource;
use Konventix\GameOps\Search\SessionSearchSource;
use Konventix\GameOps\Servers\Rcon\RconClient;
use Konventix\GameOps\Servers\Rcon\SourceRconClient;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Servers\Spawnpoint\SpawnpointDriver;
use Konventix\GameOps\Status\CurrentTargets;
use Konventix\GameOps\Status\ProbeAddress;
use Konventix\GameOps\Status\ProbeTargetSource;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\SocialIdentityAnnounced;
use Konventix\Identity\Events\SocialIdentityLinked;
use Konventix\Identity\Events\SocialIdentityUnlinked;
use Konventix\Identity\Events\UserAnonymized;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Hub\HubLink;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Search\SearchRegistry;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class GameOpsServiceProvider extends ModuleServiceProvider
{
    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'game-ops';
    }

    /**
     * The base provider's wiring, then the module's own commands: the
     * catalogue backfill (design §9.1), the lead tick and the reconcile net.
     */
    public function boot(): void
    {
        parent::boot();

        $this->registerMetrics();

        ProbeAddress::warnAboutInvalid();

        // The player server page's JSON refresh (#760): a tab polls every 15 s.
        RateLimiter::for('game-ops-servers', fn (Request $request): Limit => Limit::perMinute(30)->by('game-ops-servers:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for(GameOpsWebhookThrottle::LIMITER, fn (Request $request): Limit => app(GameOpsWebhookThrottle::class)->limit($request));

        $this->app->bind(ProbeTargetSource::class, CurrentTargets::class);

        $this->commands([
            AnnounceCatalogueCommand::class,
            AssertCs2LogAddressesCommand::class,
            LeadTickCommand::class,
            PollServerStatusCommand::class,
            PruneMinecraftChatCommand::class,
            ReconcileCommand::class,
            ResyncCommand::class,
        ]);
    }

    /**
     * ADR-0059: the catalogue entries, then the gauges answered at scrape
     * time. The counters' recorders are registered with the listeners.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...GameOpsMetrics::definitions());

        Prometheus::registerCollectorClasses([GameOpsGauges::class]);

        // The router sorts middleware by its priority list, and the throttle
        // is on it: unlisted, the recorder would run inside the throttle and
        // never see a 429. Listed first, it wraps the throttle as the route
        // file reads.
        $this->app->make(HttpKernel::class)->prependToMiddlewarePriority(RecordGameOpsWebhookMetrics::class);
    }

    /**
     * The lead tick and the reconcile net (spec §6.2, §6.6), every minute,
     * and the list-based lease resync every five minutes.
     * `withoutOverlapping(10)`, not the default 24 h, so a killed run cannot
     * block the next ones for a day. The module gate is asked per brand
     * inside the commands: the scheduler has no brand.
     */
    protected function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(LeadTickCommand::class)->everyMinute()->withoutOverlapping(10);
            $schedule->command(ReconcileCommand::class)->everyMinute()->withoutOverlapping(10);
            $schedule->command(ResyncCommand::class)->everyFiveMinutes()->withoutOverlapping(10);

            // Server status (#760, D-GOP-20): a sub-minute task, every
            // `status.poll_seconds`. The round is bounded by the probe
            // timeouts, so the 2-minute mutex is only a net for a killed run.
            $poll = $schedule->command(PollServerStatusCommand::class)->withoutOverlapping(2);

            match ((int) config('game-ops.status.poll_seconds', 30)) {
                10 => $poll->everyTenSeconds(),
                15 => $poll->everyFifteenSeconds(),
                20 => $poll->everyTwentySeconds(),
                60 => $poll->everyMinute(),
                default => $poll->everyThirtySeconds(),
            };
            $schedule->command(PruneMinecraftChatCommand::class)->dailyAt('03:40')->withoutOverlapping(60);

            // A fun CS2 server's log address (#760, D-GOP-27): a restart drops it.
            $schedule->command(AssertCs2LogAddressesCommand::class)->everyFiveMinutes()->withoutOverlapping(10);
        });
    }

    /**
     * One starting role (design §10): the people who run the servers during
     * an event need every GameOps capability a brand may hold (the
     * catalogue's servers included). Connections
     * are operator-only (`Permission::operatorOnly()`, final review M1), so
     * the role leaves them out. Materialised on activation and by
     * `permissions:sync` (ADR-0045).
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of(
                'game-ops.operator',
                'GameOps Operator',
                Permission::ManageCatalogue,
                Permission::ManageServers,
                Permission::ViewSessions,
                Permission::OperateSessions,
            ),
        ];
    }

    /**
     * The driver maps of spec §5 (D-GOP-06): Spawnpoint connections get the
     * `SpawnpointDriver`, and CS2 games get the
     * `Tmt2MatchHandler`. `bind`, not
     * `singleton`: the resolvers hold nothing, and tests swap them with
     * `app()->instance()`.
     */
    protected function registerBindings(): void
    {
        // The Minecraft chat's way back into the game (#760); tests swap it.
        $this->app->bind(RconClient::class, fn (): RconClient => new SourceRconClient((float) config('game-ops.minecraft_chat.rcon_timeout', 3.0)));

        $this->app->bind(ServerProviderResolver::class, fn (Application $app): ServerProviderResolver => new ServerProviderResolver($app, [
            ConnectionKind::Spawnpoint->value => SpawnpointDriver::class,
        ]));

        $this->app->bind(MatchHandlerResolver::class, fn (Application $app): MatchHandlerResolver => new MatchHandlerResolver($app, [
            GameEngine::Cs2->value => Tmt2MatchHandler::class,
        ]));
    }

    /**
     * The live hub's "Servers" quick link (#760): the player's server page of
     * the member's running event, shown only while the event has a server
     * switched visible, so the menu never offers an empty page. Asked as the
     * member through the same Query the page reads.
     */
    protected function registerHub(): void
    {
        $this->app->make(HubRegistry::class)->add(new HubLink(
            module: 'game-ops',
            key: 'game-ops.servers',
            label: 'Game servers',
            url: static fn (ActiveEventData $event, Authenticatable $user): ?string => $event->eventSlug !== null
                && app(ActionDispatcher::class)->as(Actor::fromPrincipal($user))->query(EventServersQuery::class, $event->eventId)->exists()
                    ? route('game-ops.event.servers', ['slug' => $event->eventSlug], absolute: false)
                    : null,
            icon: 'server',
            order: 30,
        ));
    }

    /**
     * Games, servers and sessions in the console search (#677).
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new GameSearchSource);
        $registry->add(new ServerSearchSource);
        $registry->add(new SessionSearchSource);
    }

    /**
     * The console entries (design §11). Admin entries carry no brand gate —
     * there is no brand on that host — so the capability is the filter, and
     * Platform hides an entry while the module is off for every brand in
     * scope (#420).
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'game-ops',
                label: 'Game catalogue',
                url: '/admin/game-ops/games',
                icon: 'joystick',
                order: 40,
                query: GamesQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );

        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'game-ops',
                label: 'GameOps connections',
                url: '/admin/game-ops/connections',
                icon: 'plug',
                order: 41,
                query: ConnectionsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );

        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'game-ops',
                label: 'Game sessions',
                url: '/admin/game-ops/sessions',
                icon: 'monitor-play',
                order: 42,
                query: SessionsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );

        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'game-ops',
                label: 'Game servers',
                url: '/admin/game-ops/servers',
                icon: 'server',
                order: 43,
                query: StaticServersQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'g',
            ),
        );
    }

    /**
     * Registered explicitly — modular's event discovery is off and must stay
     * off (.ai/rules/listeners.md).
     *
     * The player-account projection is ungated: Identity's events carry no
     * brand to gate on, and a brand switching GameOps on must find the
     * accounts already there. `identity:announce-social-identities` is the
     * backfill. The gated session listeners (`MatchScheduled`,
     * `MatchFinished`, `MatchCancelled`) live here too.
     */
    protected function registerListeners(): void
    {
        Event::listen(SocialIdentityLinked::class, [ProjectPlayerAccount::class, 'handleLinked']);
        Event::listen(SocialIdentityUnlinked::class, [ProjectPlayerAccount::class, 'handleUnlinked']);
        Event::listen(SocialIdentityAnnounced::class, [ProjectPlayerAccount::class, 'handleAnnounced']);
        // #285: game accounts and roster snapshots follow an account merge,
        // inside the merge transaction. Ungated.
        Event::listen(AccountsMerged::class, MoveGameOpsDataOnAccountsMerged::class);
        Event::listen(UserAnonymized::class, [ForgetPlayerAccounts::class, 'handle']);
        Event::listen(UserAnonymized::class, [ForgetSessionMembers::class, 'handle']);
        Event::listen(MatchScheduled::class, [UpsertSessionOnMatchScheduled::class, 'handle']);
        Event::listen(MatchFinished::class, [EndSessionOnMatchFinished::class, 'handle']);
        Event::listen(MatchCancelled::class, [CancelSessionOnMatchCancelled::class, 'handle']);
        Event::listen(MatchRoomMessagePosted::class, [RelayRoomMessageToServer::class, 'handle']);
        Event::listen(GameChatReceived::class, [RecordMatchChatOnServer::class, 'handle']);
        Event::listen(CompetitionRoomMessagePosted::class, [RelayCompetitionRoomMessageToMinecraft::class, 'handle']);

        // The event's slug, name, state and window for the players' server
        // page and the status probe (#760, ADR-0004), Competition's pattern:
        // ungated, backfilled by `event:replay-details --with-state`.
        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSummary::class, 'handleDetailsUpdated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);
        foreach ([EventAnnounced::class, EventPublished::class, EventUnpublished::class, EventStarted::class, EventStartUndone::class, EventConcluded::class, EventCancelled::class, EventArchived::class] as $lifecycle) {
            Event::listen($lifecycle, [ProjectEventSummary::class, 'handleLifecycle']);
        }

        // Metrics (ADR-0059): ungated, like every recorder on a module's own events.
        Event::listen(MatchSessionLive::class, [RecordGameOpsMetrics::class, 'handleLive']);
        Event::listen(MatchSessionFailed::class, [RecordGameOpsMetrics::class, 'handleFailed']);
        Event::listen(MatchSessionResultReported::class, [RecordGameOpsMetrics::class, 'handleResultReported']);
        Event::listen(DeploymentDestroyed::class, [RecordGameOpsMetrics::class, 'handleDestroyed']);
        Event::listen(ResponseReceived::class, [RecordProviderCalls::class, 'handleResponse']);
        Event::listen(ConnectionFailed::class, [RecordProviderCalls::class, 'handleConnectionFailed']);
    }

    /**
     * D-MCP-05 (ADR-0096): the game catalogue's `/v1` endpoints as MCP tools
     * (#686), and the reads of sessions and static servers (#751). Connections
     * have none (secrets), and no write of a session or a server has one: the
     * session buttons spend real servers, and a server save takes RCON and
     * join passwords, so those are API only. A save replaces the game and deletes the modes it
     * leaves out, and a retirement takes the game out of the picker, so both
     * are marked destructive.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_games', 'game-ops', 'api.v1.game-ops.games.index', 'List the brand\'s games with their mode count'),
            new McpToolSpec('get_game', 'game-ops', 'api.v1.game-ops.games.show', 'Read a game with its modes'),
            new McpToolSpec('create_game', 'game-ops', 'api.v1.game-ops.games.store', 'Create a game with its modes', 'iconMediaId is an image from list_media of the same brand. A mode key is final once saved.'),
            new McpToolSpec('update_game', 'game-ops', 'api.v1.game-ops.games.update', 'Replace a game and its modes', 'Read it first and send every mode with its id: a mode left out is deleted (refused while a match session uses it) and a saved mode\'s key never changes.', true, true),
            new McpToolSpec('retire_game', 'game-ops', 'api.v1.game-ops.games.retire', 'Take a game out of the discipline picker', 'Nothing is deleted; a discipline keeps its game. Update with isActive true brings it back.', true, true),
            new McpToolSpec('list_game_sessions', 'game-ops', 'api.v1.game-ops.sessions.index', 'List the brand\'s match sessions, newest first'),
            new McpToolSpec('get_game_session', 'game-ops', 'api.v1.game-ops.sessions.show', 'Read a match session with its servers and the desk actions open to you'),
            new McpToolSpec('list_game_servers', 'game-ops', 'api.v1.game-ops.servers.index', 'List the brand\'s static game servers'),
            new McpToolSpec('get_game_server', 'game-ops', 'api.v1.game-ops.servers.show', 'Read a static game server; passwords are never returned'),
            new McpToolSpec('get_game_server_history', 'game-ops', 'api.v1.game-ops.servers.history', 'Read a static game server\'s status history: player curve, outages and uptime'),
        );

        foreach (['start', 'retry', 'manual-server', 'configure-anyway', 'release', 'abandon'] as $button) {
            $tools->exempt("api.v1.game-ops.sessions.{$button}", 'Spends or gives back a real game server (#751): API only, a model does not press the desk\'s buttons.');
        }

        foreach (['store', 'update', 'toggle', 'destroy'] as $write) {
            $tools->exempt("api.v1.game-ops.servers.{$write}", 'Writes the RCON and join passwords of real game servers (#751): write-only, API only.');
        }
    }

    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new PlayerAccountsExporter);
    }
}
