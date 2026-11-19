<?php

declare(strict_types=1);

namespace Konventix\Competition\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Admission\Events\AdmissionHolderAssigned;
use Konventix\Admission\Events\AdmissionHolderUnassigned;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Admission\Events\AdmissionUnlocked;
use Konventix\Agenda\Events\AgendaItemAnnounced;
use Konventix\Agenda\Events\AgendaItemCancelled;
use Konventix\Agenda\Events\AgendaItemPublished;
use Konventix\Agenda\Events\AgendaItemRescheduled;
use Konventix\Community\Events\RoomActivityPinged;
use Konventix\Competition\Blocks\CompetitionListBlock;
use Konventix\Competition\Blocks\CompetitionParticipantsBlock;
use Konventix\Competition\Blocks\CompetitionPrizesBlock;
use Konventix\Competition\Blocks\CompetitionSignupCountdownBlock;
use Konventix\Competition\Blocks\CompetitionWidgetBlock;
use Konventix\Competition\Board\BoardPingCoalescer;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Board\Events\MatchStarted;
use Konventix\Competition\Board\Listeners\RefreshBoard;
use Konventix\Competition\Brackets\FormatRegistry;
use Konventix\Competition\Brackets\Formats\DoubleEliminationGenerator;
use Konventix\Competition\Brackets\Formats\GrandPrixGenerator;
use Konventix\Competition\Brackets\Formats\GroupStageGenerator;
use Konventix\Competition\Brackets\Formats\RoundRobinGenerator;
use Konventix\Competition\Brackets\Formats\SingleEliminationGenerator;
use Konventix\Competition\Brackets\Formats\SwissGenerator;
use Konventix\Competition\Console\AnnounceCompetitionsCommand;
use Konventix\Competition\Console\AnnounceEntrantsCommand;
use Konventix\Competition\Console\BackfillStagePlansCommand;
use Konventix\Competition\Console\BoardTickCommand;
use Konventix\Competition\Console\LockEntryTicketsCommand;
use Konventix\Competition\Console\ProtectProofsCommand;
use Konventix\Competition\Console\SignupWindowTickCommand;
use Konventix\Competition\Dashboard\CompetitionAttention;
use Konventix\Competition\Data\MyCompetitionsCardData;
use Konventix\Competition\Data\NextGamesCardData;
use Konventix\Competition\Data\PrizesCardData;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionRescheduled;
use Konventix\Competition\Events\CompetitionStarted;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Competition\Events\EntrantCheckedIn;
use Konventix\Competition\Events\EntrantRegistered;
use Konventix\Competition\Events\EntrantWithdrawn;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Events\MatchResultCorrected;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Competition\Events\SignupClosed;
use Konventix\Competition\Gdpr\CompetitionGdprHandler;
use Konventix\Competition\Hub\MyCompetitionsCard;
use Konventix\Competition\Hub\NextGamesCard;
use Konventix\Competition\Hub\PrizesCard;
use Konventix\Competition\Listeners\ClearMatchServer;
use Konventix\Competition\Listeners\ForgetAnonymizedParticipant;
use Konventix\Competition\Listeners\ForgetEligibilityOnRegistrationPurged;
use Konventix\Competition\Listeners\Metrics\RecordCompetitionMetrics;
use Konventix\Competition\Listeners\MoveCompetitionDataOnAccountsMerged;
use Konventix\Competition\Listeners\ProjectAdmissionPresence;
use Konventix\Competition\Listeners\ProjectAdmissionPresenceOnCheckedIn;
use Konventix\Competition\Listeners\ProjectAgendaPause;
use Konventix\Competition\Listeners\ProjectEligibilityOnRegistrationEvents;
use Konventix\Competition\Listeners\ProjectEventSummary;
use Konventix\Competition\Listeners\ProjectGameCatalogue;
use Konventix\Competition\Listeners\ProjectLinkedIdentity;
use Konventix\Competition\Listeners\ProjectMatchSessionLive;
use Konventix\Competition\Listeners\ProjectParticipantProfile;
use Konventix\Competition\Listeners\ProjectSessionState;
use Konventix\Competition\Listeners\RebroadcastRoomActivity;
use Konventix\Competition\Listeners\RecordReportedResult;
use Konventix\Competition\Listeners\RemoveLostTicketHolders;
use Konventix\Competition\Metrics\CompetitionGauges;
use Konventix\Competition\Metrics\CompetitionMetrics;
use Konventix\Competition\Prizes\PrizeSponsorUsage;
use Konventix\Competition\Proofs\ProofUploadReferences;
use Konventix\Competition\Queries\CompetitionsAdminQuery;
use Konventix\Competition\Queries\DisciplinesAdminQuery;
use Konventix\Competition\Queries\MyTeamsQuery;
use Konventix\Competition\Rooms\CompetitionRoomSubject;
use Konventix\Competition\Rooms\MatchRoomSubject;
use Konventix\Competition\Rooms\RoomAnswerMemo;
use Konventix\Competition\Search\CompetitionSearchSource;
use Konventix\Competition\Search\DisciplineSearchSource;
use Konventix\Competition\Search\EntryFootprintSource;
use Konventix\Competition\Seeding\RandomSeedSource;
use Konventix\Competition\Seeding\SeedSourceRegistry;
use Konventix\Competition\Seeding\SignupField;
use Konventix\Competition\Standings\Calculators\DoubleEliminationStandingsCalculator;
use Konventix\Competition\Standings\Calculators\GrandPrixStandingsCalculator;
use Konventix\Competition\Standings\Calculators\GroupStandingsCalculator;
use Konventix\Competition\Standings\Calculators\PointsStandingsCalculator;
use Konventix\Competition\Standings\Calculators\SingleEliminationStandingsCalculator;
use Konventix\Competition\Standings\Calculators\SwissStandingsCalculator;
use Konventix\Competition\Standings\StandingsCalculatorRegistry;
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
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\GameCatalogued;
use Konventix\GameOps\Events\GameRetired;
use Konventix\GameOps\Events\MatchSessionClosed;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\GameOps\Events\SessionRecovered;
use Konventix\GameOps\Events\SessionUnhealthy;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\SocialIdentityAnnounced;
use Konventix\Identity\Events\SocialIdentityLinked;
use Konventix\Identity\Events\SocialIdentityUnlinked;
use Konventix\Identity\Events\UserAnonymized;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Dashboard\AttentionRegistry;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Hub\HubCard;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Media\UploadReferences;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Sponsors\SponsorUsage;
use Konventix\Platform\Users\AccountFootprints;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationPurged;
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Registration\Events\RegistrationStandingAnnounced;
use Konventix\Registration\Events\RegistrationSubmitted;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Competition is Pennant-gated: a brand that runs no tournaments switches it
 * off and pays for none of it (ADR-0003).
 *
 * The eligibility projection is deliberately *not* gated — a brand switching
 * Competition on mid-event must find its existing registrations already
 * projected, or nobody could enter anything until they all re-confirmed.
 */
class CompetitionServiceProvider extends ModuleServiceProvider
{
    public static function moduleName(): string
    {
        return 'competition';
    }

    /**
     * The two default roles of design §11 (D-CMP-23, ADR-0045, #135).
     *
     * **Tournament Admin** holds eight of the nine capabilities and lists
     * them explicitly (D-CMP-51): everything except `CorrectResults`, which
     * stays with Brand Admin and with any role an operator grants it to. A
     * correction cascades through the bracket (§8.5) and standings derive
     * from it, so it is the one operation the default admin does not get.
     * **Tournament Desk** runs a tournament on the day: it sees the
     * competitions, checks teams in, draws and times the matches, and records
     * results. It does not correct a recorded result or change a roster,
     * because those are the two operations with a blast radius; roster
     * changes stay with the admin.
     *
     * `permissions:sync` narrows a Tournament Admin that still equals the
     * shipped default and leaves one an operator saved through the role
     * editor (`customized_at`) as it is (ADR-0045).
     *
     * Everything a participant does (enter, join, report, confirm, check in
     * during the window) is not a capability at all. It follows from
     * membership in a side, captaincy and the §5.1 gate.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of(
                'competition.tournament-admin',
                'Tournament Admin',
                Permission::ViewCompetitions,
                Permission::ManageDisciplines,
                Permission::ManageCompetitions,
                Permission::ManageEntrants,
                Permission::CheckInEntrants,
                Permission::ManageSchedule,
                Permission::RecordResults,
                Permission::ViewEntrantContacts,
            ),
            DefaultRole::of(
                'competition.tournament-desk',
                'Tournament Desk',
                Permission::ViewCompetitions,
                Permission::CheckInEntrants,
                Permission::RecordResults,
                Permission::ManageSchedule,
            ),
        ];
    }

    /**
     * The page blocks (competition sponsors and prizes design §5, D-CMP-46):
     * "Competition prizes", the event's competition list, one competition as a
     * widget, the participant list and the signup countdown, contributed to
     * Platform's registry like Sponsoring's blocks. Platform owns pages,
     * storage and rendering; its gate hides every one of them wherever
     * `competition` is off.
     */
    protected function registerBlockTypes(): void
    {
        $registry = $this->app->make(BlockRegistry::class);

        $registry->register(new CompetitionPrizesBlock);
        $registry->register(new CompetitionListBlock);
        $registry->register(new CompetitionWidgetBlock);
        $registry->register(new CompetitionParticipantsBlock);
        $registry->register(new CompetitionSignupCountdownBlock);
    }

    /**
     * The participant and hub budgets (rate limiters) and the metrics, on
     * top of the base provider's wiring.
     */
    public function boot(): void
    {
        parent::boot();

        $this->configureRateLimiting();
        $this->registerMetrics();

        // The signup clock of design §4, scheduled in registerSchedule() and
        // runnable by hand from docs/operations.md; and the backfill for a
        // read model built after competitions were published (#331), and the
        // one-off that protects proofs written before 0.21.0 (#322).
        $this->commands([
            SignupWindowTickCommand::class,
            AnnounceCompetitionsCommand::class,
            AnnounceEntrantsCommand::class,
            BackfillStagePlansCommand::class,
            LockEntryTicketsCommand::class,
            BoardTickCommand::class,
            ProtectProofsCommand::class,
        ]);
    }

    /**
     * Design §4: signup closes when `signup_closes_at` passes and
     * `SignupOpened` goes out when the window opens, and neither is an event
     * anybody emits — the clock has to notice. Every minute: entries stop at
     * the close date whatever the state (`Competition::signupIsOpen()`), but
     * the console's §5.4 prompts and the `SignupClosed` consumers wait on
     * the state, and a minute is the scheduler's finest grain.
     * `withoutOverlapping()` like Community's and Resources' sweeps: a run
     * behind a backlog must not stack a second pass over the same rows.
     * `callAfterResolving` so the scheduler is only built in the role that
     * runs it. The module gate is asked per brand inside the command
     * (ADR-0003), because the scheduler has no brand in context.
     *
     * `competition:board-tick` (board design §6) runs every five minutes for
     * the same reason: stalled, due and slack move with the clock, not only
     * with events, so even an event nobody touches is rebuilt at least that
     * often and a projected end that drifted quietly still gets announced.
     * `withoutOverlapping(10)` (final review I3, dated 2026-09-29): the
     * command already isolates one event's failure from the rest, so the
     * mutex only has to survive a genuinely stuck run — ten minutes, not the
     * default day, or a tick killed mid-run (OOM, pod eviction) would block
     * the next one until tomorrow.
     */
    protected function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(SignupWindowTickCommand::class)->everyMinute()->withoutOverlapping(10);
            $schedule->command(BoardTickCommand::class)->everyFiveMinutes()->withoutOverlapping(10);
        });
    }

    /**
     * ADR-0059, design §13: the two counters in the catalogue, recorded by
     * `RecordCompetitionMetrics` on this module's own events
     * (registerListeners()), and the two gauges answered by
     * `CompetitionGauges` at scrape time.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...CompetitionMetrics::definitions());

        Prometheus::registerCollectorClasses([CompetitionGauges::class]);
    }

    /**
     * The one budget every participant write spends (routes/web): ten a
     * minute per account. Named, so it is Competition's own counter rather
     * than the one every unnamed `throttle:x,y` in the application shares
     * (an unnamed throttle keys on the account alone). Keyed on the account,
     * so a LAN hall behind one address does not share it; every route on it
     * is `auth`, so there always is one.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('competition-participant', fn (Request $request): Limit => Limit::perMinute(10)
            ->by('competition-participant:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        // Opening a proof image (§8.7, #322): sixty a minute per account, so
        // a match page with several proofs and a browser re-fetching them
        // never spends the participant write budget.
        RateLimiter::for('competition-proof-read', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('competition-proof-read:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        // The hub card's refresh (design §10a): one fetch a minute per open
        // tab, so twelve leaves room for a few tabs and a reconnect burst.
        RateLimiter::for('competition-hub', fn (Request $request): Limit => Limit::perMinute(12)
            ->by('competition-hub:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));
    }

    /**
     * The bracket formats absorbed from LanBrackets (ADR-0019), registered
     * rather than switched on: a sixth format is one more `register()` call,
     * and LanBrackets' `race_heat`/`final_stage` stubs can arrive without
     * touching anything that already works.
     */
    protected function registerBindings(): void
    {
        $this->app->singleton(FormatRegistry::class, function (): FormatRegistry {
            $registry = new FormatRegistry;

            $registry->register(new SingleEliminationGenerator);
            $registry->register(new DoubleEliminationGenerator);
            $registry->register(new RoundRobinGenerator);
            $registry->register(new SwissGenerator);
            $registry->register(new GroupStageGenerator);
            $registry->register(new GrandPrixGenerator);

            return $registry;
        });

        $this->app->singleton(StandingsCalculatorRegistry::class, function (): StandingsCalculatorRegistry {
            $registry = new StandingsCalculatorRegistry;

            $registry->register(new SingleEliminationStandingsCalculator);
            $registry->register(new DoubleEliminationStandingsCalculator);
            $registry->register(new PointsStandingsCalculator);
            $registry->register(new SwissStandingsCalculator);
            $registry->register(new GroupStandingsCalculator);
            $registry->register(new GrandPrixStandingsCalculator);

            return $registry;
        });

        // Where a stage's field comes from (design §7.3). One entry today:
        // a stage seeded from signup, ordered at random until the desk drags
        // it (`ManualSeedSource`, which is an explicit override and therefore
        // never registered). `PreviousStageSeedSource` is the second entry
        // and the reason this is a registry at all — adding it is this one
        // `register()` call and nothing else, because `SeedStage` already
        // asks here and already passes nothing but the stage.
        $this->app->singleton(SeedSourceRegistry::class, function ($app): SeedSourceRegistry {
            $registry = new SeedSourceRegistry;

            $registry->register(new RandomSeedSource($app->make(SignupField::class)));

            return $registry;
        });

        // The board pings this request or job still owes (#374, D-RVB-05).
        // Scoped, never singleton: under Octane a singleton would carry one
        // request's pending events into the next and skip its pings.
        $this->app->scoped(BoardPingCoalescer::class);

        // A prize that names a sponsor keeps Sponsoring from deleting it
        // (competition sponsors and prizes design D-CSP-08), counted here and
        // asked through Platform — the direction of the block-reference
        // guard. Not gated: a reference is a reference whatever the module
        // switch says.
        $this->app->tag([PrizeSponsorUsage::class], SponsorUsage::TAG);

        // A proof is carried by a report or score entry column, not a
        // `MediaUsage` row: Platform's unattached-upload sweep asks here
        // before it deletes one (#426).
        $this->app->tag([ProofUploadReferences::class], UploadReferences::TAG);

        // The room subjects' per-request answers (#116). Scoped for the same
        // reason: a singleton would answer one request's rooms in the next.
        $this->app->scoped(RoomAnswerMemo::class);
    }

    /**
     * Design §9: the two console screens this slice ships, in the operator
     * area (ADR-0029). Admin entries carry no brand gate — there is no brand
     * on that host — so the Query of each entry's page is the only filter
     * (`canQuery()`, ADR-0015 step 4 §5.3), and the registry applies it at
     * render time.
     *
     * `order` sits with Resources' pair (40/41): both are things an
     * organizer configures per event rather than daily operations.
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'competition',
                label: 'Competitions',
                url: '/admin/competitions',
                icon: 'trophy',
                order: 50,
                query: CompetitionsAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'c',
            ),
            new NavigationItem(
                module: 'competition',
                label: 'Competition board',
                url: '/admin/competitions/board',
                icon: 'layout-grid',
                order: 51,
                query: CompetitionsAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            new NavigationItem(
                module: 'competition',
                label: 'Disciplines',
                url: '/admin/disciplines',
                icon: 'gamepad-2',
                order: 52,
                query: DisciplinesAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            // #804: "My tournaments" in the account menu beside "My tickets". It
            // was linked from the live hub's cards alone, and the hub opens at
            // check-in, so a team formed before the event had no way to its
            // invite code. Its page's own Query, like every account entry.
            new NavigationItem(
                module: 'competition',
                label: 'My tournaments',
                url: '/my/tournaments',
                icon: 'trophy',
                order: 12,
                query: MyTeamsQuery::class,
                area: NavigationItem::AREA_ACCOUNT,
            ),
        );
    }

    /**
     * Competitions and disciplines in the console search (#677, D-SRC-09), each
     * read through the Query of its own list.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new CompetitionSearchSource);
        $registry->add(new DisciplineSearchSource);
    }

    /**
     * The account page's counted line for this module (#800).
     */
    protected function registerAccountFootprints(AccountFootprints $registry): void
    {
        $registry->add(new EntryFootprintSource);
    }

    /**
     * Competition's lines in the dashboard's "needs attention" list
     * (ADR-0015 step 4, addendum §7): open disputes and unconfirmed scores,
     * behind `competition.record-results`.
     */
    protected function registerAttentionProviders(AttentionRegistry $registry): void
    {
        $registry->add(new CompetitionAttention);
    }

    /**
     * The three hub cards of design §10a (hub design §8, D-HUB-07): the
     * viewer's next matches with a nudge each, and their entries at the
     * running event, and the event's prizes (competition sponsors and prizes
     * design §5, order 42). Registered at boot for every brand and hidden by the
     * registry wherever `competition` is off (ADR-0003); no capability,
     * because the hub is already only for admitted participants.
     *
     * The closures resolve their builders per request, so the singleton
     * registry captures nothing of one (`.ai/rules/providers.md`). Orders
     * 40 to 42 put them after Agenda's *Now / Next* (20) and
     * Community's *Shoutbox* (30).
     */
    protected function registerHub(): void
    {
        $this->app->make(HubRegistry::class)->add(
            new HubCard(
                module: 'competition',
                key: 'competition.next-games',
                label: 'Next games',
                component: 'competition/hub/NextGamesCard',
                payload: static fn (ActiveEventData $event, Authenticatable $user): NextGamesCardData => app(NextGamesCard::class)($event, $user),
                order: 40,
            ),
            new HubCard(
                module: 'competition',
                key: 'competition.my-competitions',
                label: 'My competitions',
                component: 'competition/hub/MyCompetitionsCard',
                payload: static fn (ActiveEventData $event, Authenticatable $user): MyCompetitionsCardData => app(MyCompetitionsCard::class)($event, $user),
                order: 41,
            ),
            new HubCard(
                module: 'competition',
                key: 'competition.prizes',
                label: 'Prizes',
                component: 'competition/hub/PrizesCard',
                payload: static fn (ActiveEventData $event, Authenticatable $user): ?PrizesCardData => app(PrizesCard::class)($event, $user),
                order: 42,
            ),
        );
    }

    /**
     * D-MCP-05 (ADR-0096): the planning half of this module's `/v1` endpoints
     * as MCP tools (#666): disciplines, competitions, the lifecycle arrows that
     * are an organizer's (publish, unpublish, close and reopen signup, start,
     * cancel), the prizes, the stages with their plans and the board's pauses.
     * Finish, results, brackets, call to play, entrants and the desks have
     * neither endpoint nor tool.
     *
     * Hints: an update overwrites, publishing and unpublishing change what the
     * public sees and what Agenda and Sponsoring hold, cancelling cannot be
     * undone, and a prize save drops every prize it does not name, so each of
     * those is `destructive`; a create is neither. A repeat of a lifecycle
     * call is refused and changes nothing, so those are `idempotent`. No read
     * returns a person (an entrant is a count), so none is `personalData`.
     *
     * No lifecycle tool sends mail itself. A republish and a reopen put the
     * competition on `Published`, and the scheduler's one "signup closes soon"
     * reminder (`RemindSignupClosing`) then goes to the captains of incomplete
     * teams and the interested without a team when the close is under 24 hours
     * away and none was sent before; the descriptions of those two say so.
     * Closing signup and starting mail nobody (the system withdrawal mail is a
     * lost ticket's). Close, reopen and start are `destructive` as well: they
     * change what entrants can do, and a start has no way back.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_competition_disciplines', 'competition', 'api.v1.competition.disciplines.index', 'List the brand\'s disciplines'),
            new McpToolSpec('create_competition_discipline', 'competition', 'api.v1.competition.disciplines.store', 'Create a discipline: what is contested, and the defaults its competitions inherit'),
            new McpToolSpec('update_competition_discipline', 'competition', 'api.v1.competition.disciplines.update', 'Replace a discipline\'s settings', 'Send every field (read it first). The team size is frozen once a competition runs the discipline.', true, true),
            new McpToolSpec('list_competitions', 'competition', 'api.v1.competition.competitions.index', 'List the brand\'s competitions, filtered by event, status or name'),
            new McpToolSpec('get_competition', 'competition', 'api.v1.competition.competitions.show', 'Read a competition with its first stage'),
            new McpToolSpec('create_competition', 'competition', 'api.v1.competition.competitions.store', 'Create a draft competition with its first stage', 'Starts as a draft: nobody sees it until it is published.'),
            new McpToolSpec('update_competition', 'competition', 'api.v1.competition.competitions.update', 'Replace a competition\'s settings and first stage', 'Send every field (read it first). The first stage\'s format is frozen once its bracket is drawn.', true, true),
            new McpToolSpec('publish_competition', 'competition', 'api.v1.competition.competitions.publish', 'Publish a draft competition', 'Its page goes public and Agenda and Sponsoring pick it up; signup then follows its window. Mails nobody itself; a republish into a window closing within 24 h can trigger the one signup-closing reminder.', true, true),
            new McpToolSpec('unpublish_competition', 'competition', 'api.v1.competition.competitions.unpublish', 'Take a published competition back to a draft', 'Its page and its Agenda entry go away; entrants stay.', true, true),
            new McpToolSpec('cancel_competition', 'competition', 'api.v1.competition.competitions.cancel', 'Call a competition off', 'Final, and allowed while it runs (not once finished). The page stays, marked cancelled; Agenda strikes it, its chat room closes, entrants\' ticket locks end and announced matches are retracted. Entrants stay on record; nobody is mailed.', true, true),
            new McpToolSpec('get_competition_prizes', 'competition', 'api.v1.competition.prizes.show', 'List a competition\'s prizes in display order'),
            new McpToolSpec('replace_competition_prizes', 'competition', 'api.v1.competition.prizes.update', 'Replace the whole prize list', 'Prizes not in the list are removed. Send an empty list to clear them.', true, true),
            new McpToolSpec('close_competition_signup', 'competition', 'api.v1.competition.competitions.close-signup', 'Close signup of a published competition now', 'Entries stop whatever the window says; incomplete rosters wait for the organizer. Withdraws and mails nobody. Can be reopened until a bracket is drawn.', true, true),
            new McpToolSpec('reopen_competition_signup', 'competition', 'api.v1.competition.competitions.reopen-signup', 'Put a competition back on signup', 'Refused over a drawn bracket. Can mail: within a minute the scheduler sends the one signup-closing reminder (captains of incomplete teams, interested players without a team) if the close date is under 24 h away and none was sent before. Past its close date it closes again.', true, true),
            new McpToolSpec('start_competition', 'competition', 'api.v1.competition.competitions.start', 'Start a competition whose signup is closed', 'Needs a drawn first stage (a leaderboard needs none) and no incomplete roster; the drawn field must be the field. Final: no way back. Mails nobody.', true, true),
            new McpToolSpec('finish_competition', 'competition', 'api.v1.competition.competitions.finish', 'Finish a running competition', 'Final: standings freeze, entrants\' ticket locks end and its chat room closes. Refused while its last stage is still being played. Mails nobody.', true, true),
            new McpToolSpec('list_competition_stages', 'competition', 'api.v1.competition.stages.index', 'List a competition\'s stages with their plans and whether each is drawn'),
            new McpToolSpec('add_competition_stage', 'competition', 'api.v1.competition.stages.store', 'Add a stage behind the last one', 'A second bracket or a final from the previous stage\'s top entrants.'),
            new McpToolSpec('update_competition_stage', 'competition', 'api.v1.competition.stages.update', 'Replace a later stage that has not started', 'Send every field (read it first). Refused for the first stage (that is the competition\'s) and once the stage is drawn or has any match, score or standing.', true, true),
            new McpToolSpec('remove_competition_stage', 'competition', 'api.v1.competition.stages.destroy', 'Remove the last stage', 'Only an undrawn last stage behind the first can go; entrants are not touched.', true, true),
            new McpToolSpec('replace_competition_stage_plan', 'competition', 'api.v1.competition.stages.plan', 'Replace a stage\'s timing plan', 'Send the whole plan (read it first): fields and round overrides not sent are cleared. Moves the projected end shown on the public programme; the bracket and entrants are not touched.', true, true),
            new McpToolSpec('pair_next_swiss_round', 'competition', 'api.v1.competition.stages.pair-next-round', 'Pair the next round of a Swiss stage', 'Draws the next round from the standings: allowed once every match of the round is played and rounds are left; refused otherwise. The matches exist after it and cannot be taken back one by one. A bye goes to the lowest-placed entrant without one and counts as a win. Mails nobody.', true),
            new McpToolSpec('list_competition_pauses', 'competition', 'api.v1.competition.pauses.index', 'List the board pauses, optionally of one event', 'A pause with fromAgenda true belongs to the programme and cannot be changed here.'),
            new McpToolSpec('create_competition_pause', 'competition', 'api.v1.competition.pauses.store', 'Enter a pause that stops or slows an event\'s tournaments', 'Moves the projected end of the event\'s competitions, which the public programme shows.'),
            new McpToolSpec('update_competition_pause', 'competition', 'api.v1.competition.pauses.update', 'Replace a hand-made pause', 'Send every field (read it first). Refused for a pause from the programme.', true, true),
            new McpToolSpec('delete_competition_pause', 'competition', 'api.v1.competition.pauses.destroy', 'Delete a hand-made pause', 'Refused for a pause from the programme.', true, true),
            new McpToolSpec('list_competition_entrants', 'competition', 'api.v1.competition.entrants.index', 'List a competition\'s entries with their rosters', null, false, null, true),
        );

        // #687: an organizer entering a person mails or pushes that person (the
        // entry-confirmed notice), which a tool call must not do on a model's
        // say-so. The API serves scripts that mean it (operator decision, #680).
        $tools->exempt('api.v1.competition.entrants.store', 'It tells the person it enters by mail or push; API only, by decision.');
    }

    /**
     * The competition and match rooms (spec A3.2, ADR-0078): Community owns
     * the rooms; Competition answers who may read, write and moderate them.
     */
    protected function registerRoomSubjects(): void
    {
        $registry = $this->app->make(RoomSubjectRegistry::class);
        $registry->register(new CompetitionRoomSubject);
        $registry->register(new MatchRoomSubject);
    }

    protected function registerListeners(): void
    {
        Event::listen(
            RegistrationSubmitted::class,
            [ProjectEligibilityOnRegistrationEvents::class, 'handleSubmitted'],
        );

        Event::listen(
            RegistrationConfirmed::class,
            [ProjectEligibilityOnRegistrationEvents::class, 'handleConfirmed'],
        );

        // …and takes it back (final review, part 2, I1). Neither event
        // carries a brand, so the listener finds the row by registration
        // alone, as Resources does. `registration:announce-standing` is the
        // backfill, for registrations that never emitted their events.
        Event::listen(RegistrationCancelled::class, [ProjectEligibilityOnRegistrationEvents::class, 'handleCancelled']);
        Event::listen(RegistrationRejected::class, [ProjectEligibilityOnRegistrationEvents::class, 'handleRejected']);
        // D-CHK-06: a purged abandoned checkout leaves no eligibility row.
        Event::listen(RegistrationPurged::class, ForgetEligibilityOnRegistrationPurged::class);
        Event::listen(RegistrationStandingAnnounced::class, [ProjectEligibilityOnRegistrationEvents::class, 'handleStandingAnnounced']);

        // Names for every participant and public page (design §10). Not
        // gated either, and for the same reason as the eligibility
        // projection above: a brand switching Competition on mid-event must
        // find the names already there, or every roster would render as
        // dashes until each person happened to edit their profile.
        Event::listen(UserRegistered::class, [ProjectParticipantProfile::class, 'handle']);
        Event::listen(UserProfileUpdated::class, [ProjectParticipantProfile::class, 'handle']);

        // The second way this module learns a person was erased (#336) — the
        // first is this module's own GDPR handler. Not gated either, for the
        // same reason as the two projections above: a tombstone is a fact
        // about the person, not about whether a brand runs tournaments, and
        // a brand that switches `competition` on after this event fired must
        // never be able to bring the person back with a backfill. See the
        // listener's own docblock for why both triggers earn their keep.
        Event::listen(UserAnonymized::class, [ForgetAnonymizedParticipant::class, 'handle']);

        // Which provider accounts a person has linked, for a discipline's
        // `requires_linked_provider` (design §5.6). Global, like the names
        // above, because the link belongs to the person and not to a brand.
        // Ungated like them: these events carry no brand to gate on, and a
        // brand switching Competition on must find the links already there.
        // `identity:announce-social-identities` is the backfill.
        Event::listen(SocialIdentityLinked::class, [ProjectLinkedIdentity::class, 'handleLinked']);
        Event::listen(SocialIdentityUnlinked::class, [ProjectLinkedIdentity::class, 'handleUnlinked']);
        Event::listen(SocialIdentityAnnounced::class, [ProjectLinkedIdentity::class, 'handleAnnounced']);
        Event::listen(AccountsMerged::class, [ProjectLinkedIdentity::class, 'handleAccountsMerged']);

        // #285: the person's tournament rows move with an account merge,
        // inside the merge transaction. Ungated, like the projection above.
        Event::listen(AccountsMerged::class, MoveCompetitionDataOnAccountsMerged::class);

        // GameOps' catalogue, for the discipline editor's game and mode
        // picker (ADR-0062, GameOps design §9.1). Ungated like the
        // projections above; `game-ops:announce-catalogue` backfills it.
        Event::listen(GameCatalogued::class, [ProjectGameCatalogue::class, 'handleCatalogued']);
        Event::listen(GameRetired::class, [ProjectGameCatalogue::class, 'handleRetired']);

        // The event's slug and name for the public tournament pages (design
        // §10): `/events/{slug}/tournaments` resolves against this module's
        // own copy, because Event's model is out of reach (ADR-0004). Ungated
        // for the same reason as the two projections above;
        // `event:replay-details` backfills it.
        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSummary::class, 'handleDetailsUpdated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);

        // …and its lifecycle state, which decides whether those pages are
        // public at all: a draft event's tournaments must not be reachable
        // by guessing a slug (Event's own landing page 404s it). Backfilled
        // by `event:replay-details --with-state`.
        Event::listen(EventAnnounced::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventPublished::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventUnpublished::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventStarted::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventStartUndone::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventConcluded::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventCancelled::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventArchived::class, [ProjectEventSummary::class, 'handleLifecycle']);

        // What the door has seen (design §6). A competition may require that
        // every roster member was scanned at the event entrance before the
        // team is checked in, and Admission owns that fact — so it arrives on
        // Admission's public events and is projected into this module's own
        // `competition_admission_presence` (ADR-0004). Nothing here ever
        // queries Admission.
        //
        // **These six ARE gated**, on the brand each event names, unlike the
        // two projections above: door presence is worth nothing to a brand
        // that runs no tournaments, and #298 asks for the short circuit by
        // name. The gate lives inside the listener because these events
        // arrive on the entrance host, on a webhook and from a console
        // command, none of which carries a brand in context (ADR-0003). What
        // it costs is not nothing: `AdmissionOwnershipAnnounced` carries no
        // scan timestamp, so a brand that switches the module on mid-event
        // cannot recover `checked_in_at` — the listener's class docblock has
        // that in full.
        //
        // `AdmissionHolderAssigned` is the main path and §6 is right about
        // it: a registration-derived admission is issued with `holder_user_id`
        // null and is named later. The other two are additions for the cases
        // that path never reaches — a crew badge, which names its holder on
        // `AdmissionIssued` and emits nothing else, and the #292 backfill,
        // which is the only way an admission older than this read model
        // enters it. Resources consumes the same five (`ResourcesServiceProvider`).
        // See the listener's own notes and the design's §14.
        Event::listen(AdmissionIssued::class, [ProjectAdmissionPresence::class, 'handleIssued']);
        Event::listen(AdmissionHolderAssigned::class, [ProjectAdmissionPresence::class, 'handleHolderAssigned']);
        Event::listen(AdmissionHolderUnassigned::class, [ProjectAdmissionPresence::class, 'handleHolderUnassigned']);
        // Queued after commit (#718): the scan is fired inside the door's
        // transaction and must not fail over a presence stamp.
        Event::listen(AdmissionCheckedIn::class, ProjectAdmissionPresenceOnCheckedIn::class);
        Event::listen(AdmissionCheckInCancelled::class, [ProjectAdmissionPresence::class, 'handleCheckInCancelled']);
        Event::listen(AdmissionRevoked::class, [ProjectAdmissionPresence::class, 'handleRevoked']);
        Event::listen(AdmissionOwnershipAnnounced::class, [ProjectAdmissionPresence::class, 'handleOwnershipAnnounced']);

        // D-CMP-39, ADR-0085: a ticket a live entry locked stopped holding —
        // revoked, or refused when the lock was asked for. Another valid
        // ticket is locked instead; otherwise the member leaves (a solo
        // entry is withdrawn with `ticket_lost`). Queued after commit and
        // gated on the event's brand inside the listener.
        Event::listen(AdmissionUnlocked::class, RemoveLostTicketHolders::class);

        // The recorders behind §13's two counters, on this module's own
        // events. They need no gate: these events only exist where a brand
        // runs tournaments.
        Event::listen(EntrantRegistered::class, [RecordCompetitionMetrics::class, 'handleEntrantRegistered']);
        Event::listen(EntrantCheckedIn::class, [RecordCompetitionMetrics::class, 'handleEntrantCheckedIn']);
        Event::listen(EntrantWithdrawn::class, [RecordCompetitionMetrics::class, 'handleEntrantWithdrawn']);
        Event::listen(MatchScheduled::class, [RecordCompetitionMetrics::class, 'handleMatchScheduled']);
        Event::listen(MatchFinished::class, [RecordCompetitionMetrics::class, 'handleMatchFinished']);

        // The competition board's forget-and-ping (board design §6): every
        // input of the board, one listener. `BoardInputChanged` covers the
        // writes no contract event announces (plans, pauses, draws, closes).
        foreach ([
            BoardInputChanged::class,
            MatchStarted::class,
            MatchScheduled::class,
            MatchFinished::class,
            MatchResultCorrected::class,
            EntrantRegistered::class,
            EntrantWithdrawn::class,
            EntrantCheckedIn::class,
            CompetitionPublished::class,
            CompetitionRescheduled::class,
            CompetitionDetailsChanged::class,
            CompetitionStarted::class,
            CompetitionFinished::class,
            CompetitionCancelled::class,
            CompetitionUnpublished::class,
            SignupClosed::class,
        ] as $trigger) {
            Event::listen($trigger, [RefreshBoard::class, 'handle']);
        }

        // A programme item flagged "pauses tournaments" becomes a board pause
        // (board design §8.2, D-CMP-33). Ungated, like the projections above:
        // a brand that switches Competition on after Agenda already flagged
        // an item must find the pause in place. `AgendaItemAnnounced` is the
        // backfill (`agenda:announce-items`).
        Event::listen(AgendaItemPublished::class, [ProjectAgendaPause::class, 'handlePublished']);
        Event::listen(AgendaItemRescheduled::class, [ProjectAgendaPause::class, 'handleRescheduled']);
        Event::listen(AgendaItemCancelled::class, [ProjectAgendaPause::class, 'handleCancelled']);
        Event::listen(AgendaItemAnnounced::class, [ProjectAgendaPause::class, 'handleAnnounced']);

        // GameOps' sessions (GameOps spec §9.4, board design §8.4). Gated per
        // event brand inside each listener. The `Konventix\GameOps\Events\`
        // imports are the sanctioned exception (ADR-0004, GameOpsBoundaryTest).
        Event::listen(MatchSessionLive::class, [ProjectMatchSessionLive::class, 'handle']);
        Event::listen(MatchSessionResultReported::class, [RecordReportedResult::class, 'handle']);
        Event::listen(MatchSessionFailed::class, [ProjectSessionState::class, 'handleFailed']);
        Event::listen(SessionUnhealthy::class, [ProjectSessionState::class, 'handleUnhealthy']);
        Event::listen(SessionRecovered::class, [ProjectSessionState::class, 'handleRecovered']);

        // The badge follows the session (#423): GameOps closing it, and this
        // module's own end of the match, both clear what a failure left.
        Event::listen(MatchSessionClosed::class, [ProjectSessionState::class, 'handleClosed']);
        Event::listen(MatchFinished::class, [ProjectSessionState::class, 'handleFinished']);
        Event::listen(MatchCancelled::class, [ProjectSessionState::class, 'handleCancelled']);
        Event::listen(DeploymentDestroyed::class, [ClearMatchServer::class, 'handle']);

        // Community's "a line landed in a room" becomes the desk inbox's
        // live ping for the competition the room belongs to (0.21.0, A7.2).
        Event::listen(RoomActivityPinged::class, [RebroadcastRoomActivity::class, 'handle']);
    }

    /**
     * The two messages §5.4 owes people, the one §8.2 does, and the pre-signup
     * four of D-CMP-43 (entry confirmed, the two signup reminders, and the
     * system withdrawal of D-CMP-39).
     *
     * Both locales ship (ADR-0068); English is the default and the fallback,
     * and the German bodies address the reader as *du*.
     *
     * Two keys rather than one template branching on `@if ($filled)`: the
     * caller knows which of the two happened, and a Blade directive glued to
     * a neighbouring word is left as literal text
     * (.ai/rules/app-modules-src.md) — a trap not worth stepping near for a
     * branch that buys nothing.
     */
    protected function registerMessageTemplates(): void
    {
        $registry = $this->app->make(TemplateRegistry::class);

        $registry->register(new MessageTemplate(
            key: 'competition.roster-filled',
            subjects: [
                'de' => 'Du spielst bei {{ $competitionName }} für {{ $teamName }}',
                'en' => 'You are playing {{ $competitionName }} for {{ $teamName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Turnier: <strong>{{ $competitionName }}</strong><br>
                    Team: <strong>{{ $teamName }}</strong></p>
                    <p>Deine Teams und Anmeldungen findest du unter „Meine Turniere".</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Tournament: <strong>{{ $competitionName }}</strong><br>
                    Team: <strong>{{ $teamName }}</strong></p>
                    <p>Your teams and entries are under "My tournaments".</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'competitionName' => 'Counter-Strike 2 — 5v5',
                'teamName' => 'Die Kellerkinder',
                'detail' => 'The organizers added you to the team for this tournament.',
            ],
        ));

        /*
         * "…the other side is notified" (§8.2, step 1). Sent to every roster
         * member of the opposing side rather than to its captain alone: the
         * person who can confirm is whoever is sitting at a keyboard, and a
         * match waiting on one absent captain is the stall this exists to
         * avoid.
         *
         * The desk is *not* notified here, although §8.2 says it is told
         * about a dispute. Competition keeps no list of who is on the desk —
         * capabilities are per brand role (ADR-0013) and `SendMessage`
         * addresses a person — so the desk hears about a dispute from its own
         * screen and from §13's open-dispute alert. Recorded in the design's
         * §14.
         */
        $registry->register(new MessageTemplate(
            key: 'competition.result-reported',
            subjects: [
                'de' => 'Ergebnis gemeldet: {{ $competitionName }}',
                'en' => 'A result was reported: {{ $competitionName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Turnier: <strong>{{ $competitionName }}</strong><br>
                    Gegner: <strong>{{ $teamName }}</strong></p>
                    <p>Unter „Meine Turniere" kannst du das Ergebnis bestätigen oder widersprechen.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Zum Spiel</a></p>
                    @endisset
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Tournament: <strong>{{ $competitionName }}</strong><br>
                    Opponent: <strong>{{ $teamName }}</strong></p>
                    <p>Confirm it or report your own result under "My tournaments".</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Open the match</a></p>
                    @endisset
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'url' => 'https://example.test/events/lan-2026/tournaments/cs2/matches/01J00000000000000000000000',
                'competitionName' => 'Counter-Strike 2 — 5v5',
                'teamName' => 'Die Kellerkinder',
                'detail' => 'The opposing team reported a result. Confirm it or report your own.',
            ],
        ));

        // §12's two remaining notices (design §14, "§12 reconciled", fix
        // round): the other side of a disputed match, and a roster whose team
        // was checked in.
        $registry->register(new MessageTemplate(
            key: 'competition.match-disputed',
            subjects: [
                'de' => 'Streitfall um euer Ergebnis: {{ $competitionName }}',
                'en' => 'Your result was disputed: {{ $competitionName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Turnier: <strong>{{ $competitionName }}</strong><br>
                    Angefochten von: <strong>{{ $teamName }}</strong></p>
                    <p>Unter „Meine Turniere" siehst du das Spiel und später die Entscheidung.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Zum Spiel</a></p>
                    @endisset
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Tournament: <strong>{{ $competitionName }}</strong><br>
                    Disputed by: <strong>{{ $teamName }}</strong></p>
                    <p>The match and, later, the decision are under "My tournaments".</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Open the match</a></p>
                    @endisset
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'url' => 'https://example.test/events/lan-2026/tournaments/cs2/matches/01J00000000000000000000000',
                'competitionName' => 'Counter-Strike 2 — 5v5',
                'teamName' => 'Die Kellerkinder',
                'detail' => 'Your opponent disputed the result. The organizers decide.',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'competition.checked-in',
            subjects: [
                'de' => '{{ $teamName }} ist eingecheckt: {{ $competitionName }}',
                'en' => '{{ $teamName }} is checked in: {{ $competitionName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Turnier: <strong>{{ $competitionName }}</strong><br>
                    Team: <strong>{{ $teamName }}</strong></p>
                    <p>Eure Spiele findest du unter „Meine Turniere".</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Tournament: <strong>{{ $competitionName }}</strong><br>
                    Team: <strong>{{ $teamName }}</strong></p>
                    <p>Your matches are under "My tournaments".</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'competitionName' => 'Counter-Strike 2 — 5v5',
                'teamName' => 'Die Kellerkinder',
                'detail' => 'The organizers checked your team in.',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'competition.entry-declined',
            subjects: [
                'de' => '{{ $teamName }} startet nicht bei {{ $competitionName }}',
                'en' => '{{ $teamName }} will not play {{ $competitionName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Turnier: <strong>{{ $competitionName }}</strong><br>
                    Team: <strong>{{ $teamName }}</strong></p>
                    <p>Der Platz ist wieder frei. Wenn ihr vollzählig werdet, sprecht die Turnierleitung an.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Tournament: <strong>{{ $competitionName }}</strong><br>
                    Team: <strong>{{ $teamName }}</strong></p>
                    <p>The slot is free again. Talk to the organizers if you can field a full roster.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'competitionName' => 'Counter-Strike 2 — 5v5',
                'teamName' => 'Die Kellerkinder',
                'detail' => 'The team was not complete when signup closed.',
            ],
        ));

        /*
         * D-CMP-43, the pre-signup mails. Four keys: on
         * `competition.entries` an entry that stands and the two reminders a
         * day before signup closes (one per audience, because a template
         * branching on who reads it is a trap, `.ai/rules/app-modules-src.md`),
         * and on the non-suppressible `competition.ticket-lost` the
         * transactional one the system sends when somebody's ticket takes them
         * out of the field. The "team complete" mail is the existing
         * `competition.roster-filled`.
         */
        $registry->register(new MessageTemplate(
            key: 'competition.entry-confirmed',
            subjects: [
                'de' => 'Angemeldet: {{ $competitionName }}',
                'en' => 'You are signed up: {{ $competitionName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Turnier: <strong>{{ $competitionName }}</strong><br>
                    Team: <strong>{{ $teamName }}</strong></p>
                    <p>Deine Anmeldungen findest du unter „Meine Turniere".</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Zum Turnier</a></p>
                    @endisset
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Tournament: <strong>{{ $competitionName }}</strong><br>
                    Team: <strong>{{ $teamName }}</strong></p>
                    <p>Your entries are under "My tournaments".</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Open the tournament</a></p>
                    @endisset
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'url' => 'https://example.test/events/lan-2026/tournaments/cs2',
                'competitionName' => 'Counter-Strike 2 — 5v5',
                'teamName' => 'Die Kellerkinder',
                'detail' => 'Your team is signed up for this tournament.',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'competition.signup-closing-team',
            subjects: [
                'de' => 'Anmeldeschluss naht: {{ $competitionName }}',
                'en' => 'Signup closes soon: {{ $competitionName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>Die Anmeldung zu <strong>{{ $competitionName }}</strong> schließt am <strong>{{ $closesAt }}</strong>.</p>
                    <p>Dein Team <strong>{{ $teamName }}</strong> ist noch nicht vollzählig: Es fehlen noch {{ $missingPlayers }} Mitspieler. Teile den Einladungscode oder den QR-Code unter „Meine Turniere" mit ihnen, damit ihr bis dahin komplett seid. Danach entscheidet die Turnierleitung, ob euer Platz bleibt.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Zum Turnier</a></p>
                    @endisset
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>Signup for <strong>{{ $competitionName }}</strong> closes on <strong>{{ $closesAt }}</strong>.</p>
                    <p>Your team <strong>{{ $teamName }}</strong> is not complete yet: {{ $missingPlayers }} more player(s) are missing. Share the invite code or the QR code under "My tournaments" with them so you are complete by then. After that the organizers decide whether your place stays.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Open the tournament</a></p>
                    @endisset
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'url' => 'https://example.test/events/lan-2026/tournaments/cs2',
                'competitionName' => 'Counter-Strike 2 — 5v5',
                'closesAt' => '20.11.2026 10:00 CET',
                'teamName' => 'Die Kellerkinder',
                'missingPlayers' => 2,
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'competition.signup-closing-interest',
            subjects: [
                'de' => 'Anmeldeschluss naht: {{ $competitionName }}',
                'en' => 'Signup closes soon: {{ $competitionName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>Die Anmeldung zu <strong>{{ $competitionName }}</strong> schließt am <strong>{{ $closesAt }}</strong>.</p>
                    <p>Du stehst auf der Liste derer, die mitspielen würden, bist aber noch in keinem Team. Gründe ein Team oder tritt einem mit dem Einladungscode bei, solange die Anmeldung offen ist.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Zum Turnier</a></p>
                    @endisset
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>Signup for <strong>{{ $competitionName }}</strong> closes on <strong>{{ $closesAt }}</strong>.</p>
                    <p>You are on the list of people who would play, but you are not on a team yet. Start a team or join one with its invite code while signup is open.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Open the tournament</a></p>
                    @endisset
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'url' => 'https://example.test/events/lan-2026/tournaments/cs2',
                'competitionName' => 'Counter-Strike 2 — 5v5',
                'closesAt' => '20.11.2026 10:00 CET',
            ],
        ));

        // D-CMP-39, D-CMP-43: a player's ticket stopped holding and they
        // left the entry — sent by `RemoveLostTicketHolder` to the person and,
        // in a team, to its captain, once per entry. Transactional: `urgent`
        // and on the non-suppressible `competition.ticket-lost`
        // (`NotifiesRosterMembers`). The subject fits both readers; `detail`
        // says which of the two it is, in the reader's own locale.
        $registry->register(new MessageTemplate(
            key: 'competition.entry-withdrawn-by-system',
            subjects: [
                'de' => 'Änderung an deiner Turnieranmeldung: {{ $competitionName }}',
                'en' => 'A change to your tournament entry: {{ $competitionName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Turnier: <strong>{{ $competitionName }}</strong><br>
                    Team: <strong>{{ $teamName }}</strong></p>
                    <p>Wenn das ein Irrtum ist, sprich die Turnierleitung an.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Zum Turnier</a></p>
                    @endisset
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>{{ __($detail) }}</p>
                    <p>Tournament: <strong>{{ $competitionName }}</strong><br>
                    Team: <strong>{{ $teamName }}</strong></p>
                    <p>If this is a mistake, talk to the organizers.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Open the tournament</a></p>
                    @endisset
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'url' => 'https://example.test/events/lan-2026/tournaments/cs2',
                'competitionName' => 'Counter-Strike 2 — 5v5',
                'teamName' => 'Die Kellerkinder',
                'detail' => 'Your ticket for the event is no longer valid, so you are no longer in this tournament.',
            ],
        ));

        // Board design §8.5: the desk asks the sides of a round's open
        // matches to play. Addressed to every roster member, like the
        // result notice, because whoever is at a keyboard can start.
        //
        // Final review I1: the payload carries `bracketLabel`/`roundLabel`
        // as English catalog keys plus their `:placeholder` values
        // (`EntrantNoticeData`), never a pre-rendered label — the desk's own
        // locale must not leak into what the recipient reads. Each body
        // resolves both itself, through `TemplateRenderer`'s
        // `Locales::within()`, with `{{ __($field, $field) }}` —
        // `TemplateOverrideGuard`'s allowed shape, which a `@php` block or a
        // literal string could not use — and hides the bracket prefix with
        // `@isset` for the one-bracket formats that carry none, matching
        // `matchLabel.ts`'s `roundLabel()` vocabulary on the console side.
        $registry->register(new MessageTemplate(
            key: 'competition.call-to-play',
            subjects: [
                'de' => 'Ihr seid dran: {{ $competitionName }}',
                'en' => 'You are up: {{ $competitionName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>Ihr seid dran: <strong>{{ $competitionName }}</strong>,
                    @isset($bracketLabel)
                    {{ __($bracketLabel, $bracketLabelParams) }} ·
                    @endisset
                    {{ __($roundLabel, $roundLabelParams) }} gegen <strong>{{ $opponentName }}</strong>.</p>
                    <p>Bitte meldet euch bei der Turnierleitung oder startet das Match.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Zum Spiel</a></p>
                    @endisset
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>You are up: <strong>{{ $competitionName }}</strong>,
                    @isset($bracketLabel)
                    {{ __($bracketLabel, $bracketLabelParams) }} ·
                    @endisset
                    {{ __($roundLabel, $roundLabelParams) }} against <strong>{{ $opponentName }}</strong>.</p>
                    <p>Please come to the tournament desk or start the match.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Open the match</a></p>
                    @endisset
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'url' => 'https://example.test/events/lan-2026/tournaments/cs2/matches/01J00000000000000000000000',
                'competitionName' => 'Counter-Strike 2 — 5v5',
                'teamName' => 'Die Kellerkinder',
                'detail' => '',
                'bracketLabel' => 'Losers',
                'bracketLabelParams' => [],
                'roundLabel' => 'Round :round',
                'roundLabelParams' => ['round' => '2'],
                'opponentName' => 'Die Dachbodenbande',
            ],
        ));
    }

    /**
     * The topics the roster notices go through (#433). Until then they were
     * sent without a topic, which means mail only and no preference gate, so
     * a match call never reached push or the bell.
     *
     * `competition.matches` is what a person is waiting on at a keyboard, so
     * push is on by default; `competition.entries` is bookkeeping about a
     * signup, so push is offered and off until the person turns it on.
     * Neither is digestable: a call to play must not wait in a 30-minute
     * window or for the end of quiet hours (`HoldPolicy` holds digestable
     * topics only).
     *
     * `competition.ticket-lost` carries the one transactional notice
     * (D-CMP-43, D-CMP-39): `competition.entry-withdrawn-by-system`, sent
     * when a lost ticket took somebody out of an entry. **Not suppressible**
     * — the way Messaging marks a notice a preference must not silence
     * (`commerce.dunning`, `identity.email-missing`) — so a person who turned
     * `competition.entries` off still learns that they, or a member of their
     * team, are out. A topic rather than none, so the bell keeps its in-app
     * row beside the mail; push stays out, because a non-suppressible topic
     * takes no opt-in.
     */
    protected function registerMessageTopics(): void
    {
        $topics = $this->app->make(TopicRegistry::class);

        $topics->register(new Topic(
            key: 'competition.matches',
            label: 'My matches',
            defaultChannels: [Channel::InApp, Channel::Push, Channel::Mail],
            suppressible: true,
            digestable: false,
        ));

        $topics->register(new Topic(
            key: 'competition.entries',
            label: 'My tournament entries',
            defaultChannels: [Channel::InApp, Channel::Mail],
            suppressible: true,
            digestable: false,
            optInChannels: [Channel::Push],
        ));

        $topics->register(new Topic(
            key: 'competition.ticket-lost',
            label: 'Tournament entries after a ticket became invalid',
            defaultChannels: [Channel::InApp, Channel::Mail],
            suppressible: false,
            digestable: false,
        ));
    }

    /**
     * Same shape as Staffing's, and registered for the same reason.
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new CompetitionGdprHandler);
    }
}
