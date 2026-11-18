<?php

declare(strict_types=1);

namespace Konventix\Admission\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Admission\Actions\SaveBrandBadgeRules;
use Konventix\Admission\Actions\SendClaimLink;
use Konventix\Admission\Audience\AdmissionEventAttendance;
use Konventix\Admission\Audience\AdmissionEventAudience;
use Konventix\Admission\Audience\AdmissionHolderAudience;
use Konventix\Admission\Audience\AdmissionTicketHolding;
use Konventix\Admission\Console\AnnounceAdmissionOwnershipCommand;
use Konventix\Admission\Console\CloseExpiredPresenceWindowsCommand;
use Konventix\Admission\Console\ExpireLabelJobsCommand;
use Konventix\Admission\Console\NormalizeCrewTicketsCommand;
use Konventix\Admission\Console\ReleaseAdmissionLocksCommand;
use Konventix\Admission\Console\ReplayPresenceCommand;
use Konventix\Admission\Console\RotateEntranceSigningKeyCommand;
use Konventix\Admission\Data\BrandBadgeRulesData;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Admission\Events\AdmissionHolderAssigned;
use Konventix\Admission\Events\AdmissionHolderUnassigned;
use Konventix\Admission\Events\AdmissionLocked;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Admission\Events\AdmissionUnlocked;
use Konventix\Admission\Events\CheckInRejected;
use Konventix\Admission\Events\ClaimLinkIssued;
use Konventix\Admission\Events\ClaimLinkRevoked;
use Konventix\Admission\Events\ClaimLinkSent;
use Konventix\Admission\Events\ConsoleCheckInRecorded;
use Konventix\Admission\Events\ParticipantAdmitted;
use Konventix\Admission\Events\ParticipantHubAccessEnded;
use Konventix\Admission\Gdpr\AdmissionGdprHandler;
use Konventix\Admission\Hub\MyTicketLink;
use Konventix\Admission\Imports\AdmissionImportSummary;
use Konventix\Admission\Labels\BadgeRuleBook;
use Konventix\Admission\Listeners\EndHubAccessOnAdmissionRevoked;
use Konventix\Admission\Listeners\EndHubAccessOnEventClosed;
use Konventix\Admission\Listeners\ExpireFirstLabelOnCheckInCancelled;
use Konventix\Admission\Listeners\FillBuyerOnRegistrationOwnershipAnnounced;
use Konventix\Admission\Listeners\IssueAdmissionsOnRegistrationAmended;
use Konventix\Admission\Listeners\IssueAdmissionsOnRegistrationConfirmed;
use Konventix\Admission\Listeners\IssueCrewAdmissionOnCrewMemberAdded;
use Konventix\Admission\Listeners\LockAdmissionOnLockRequested;
use Konventix\Admission\Listeners\Metrics\RecordAdmissionTokenMetrics;
use Konventix\Admission\Listeners\Metrics\RecordCheckInCancelledMetrics;
use Konventix\Admission\Listeners\Metrics\RecordConsoleCheckInMetrics;
use Konventix\Admission\Listeners\Metrics\RecordHolderMetrics;
use Konventix\Admission\Listeners\Metrics\RecordLockMetrics;
use Konventix\Admission\Listeners\Metrics\RecordPresenceMetrics;
use Konventix\Admission\Listeners\MintEntranceSigningKeyOnBrandCreated;
use Konventix\Admission\Listeners\MoveAdmissionDataOnAccountsMerged;
use Konventix\Admission\Listeners\ProjectAdmissionSeat;
use Konventix\Admission\Listeners\ProjectEventDaysOnEventDaysChanged;
use Konventix\Admission\Listeners\ProjectEventStation;
use Konventix\Admission\Listeners\ProjectEventSummary;
use Konventix\Admission\Listeners\ProjectPerson;
use Konventix\Admission\Listeners\ProjectPresenceOnAdmissionCheckedIn;
use Konventix\Admission\Listeners\ProjectPresenceOnAdmissionCheckInCancelled;
use Konventix\Admission\Listeners\ProjectReentryPolicyOnEventReentryPolicyChanged;
use Konventix\Admission\Listeners\ProjectRegistrationSummary;
use Konventix\Admission\Listeners\PruneCheckIns;
use Konventix\Admission\Listeners\PruneEventPresence;
use Konventix\Admission\Listeners\QueueLabelOnFirstCheckIn;
use Konventix\Admission\Listeners\ReleaseAdmissionLocksOnLockReleased;
use Konventix\Admission\Listeners\ReleaseLocksOnAdmissionRevoked;
use Konventix\Admission\Listeners\RemoveRegistrationProjectionsOnRegistrationPurged;
use Konventix\Admission\Listeners\RevokeAdmissionsOnRegistrationCancelled;
use Konventix\Admission\Listeners\RevokeCrewAdmissionOnCrewMemberRemoved;
use Konventix\Admission\Listeners\RevokeUnitsOnRegistrationQuantityReduced;
use Konventix\Admission\Metrics\AdmissionGauges;
use Konventix\Admission\Metrics\AdmissionMetrics;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Queries\EventAdmissionStatsQuery;
use Konventix\Admission\Queries\HeldAdmissionsQuery;
use Konventix\Admission\Queries\TurnoutQuery;
use Konventix\Admission\Reconciliation\AdmissionDriftSource;
use Konventix\Admission\Search\TicketFootprintSource;
use Konventix\Admission\Search\TicketSearchSource;
use Konventix\Admission\Support\BuildTicketManager;
use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Retention\RetentionCategoryRegistry;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDaysChanged;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventReentryPolicyChanged;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\VenueAssigned;
use Konventix\Event\Events\VenueUnassigned;
use Konventix\Event\Events\VenueUpdated;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Messaging\Contracts\AdmittedAudience;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Audience\EventAttendance;
use Konventix\Platform\Audience\EventAudience;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Events\AdmissionLockReleased;
use Konventix\Platform\Events\AdmissionLockRequested;
use Konventix\Platform\Events\BrandCreated;
use Konventix\Platform\Features\BrandSettingsCard;
use Konventix\Platform\Features\BrandSettingsCardRegistry;
use Konventix\Platform\Hub\HubLink;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Reconciliation\DriftSource;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Platform\Users\AccountFootprints;
use Konventix\Registration\Events\RegistrationAmended;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationOwnershipAnnounced;
use Konventix\Registration\Events\RegistrationPurged;
use Konventix\Registration\Events\RegistrationQuantityReduced;
use Konventix\Registration\Events\RegistrationStandingAnnounced;
use Konventix\Resources\Events\ResourceBookingConfirmed;
use Konventix\Resources\Events\ResourceBookingReleased;
use Konventix\Resources\Events\ResourceBookingStanding;
use Konventix\Resources\Events\StationChanged;
use Konventix\Staffing\Events\CrewMemberAdded;
use Konventix\Staffing\Events\CrewMemberRemoved;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class AdmissionServiceProvider extends ModuleServiceProvider
{
    /**
     * Core module: always active for every brand, never gated.
     */
    protected bool $gateable = false;

    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'admission';
    }

    /**
     * `parent::boot()` first — routes, listeners, slots and the GDPR
     * handler come from the base class hooks; the metric catalogue is the
     * one thing the base class has no hook for (ADR-0059), the same
     * reasoning `ResourcesServiceProvider`/`MessagingServiceProvider` give.
     */
    public function boot(): void
    {
        parent::boot();

        $this->configureRateLimiting();
        $this->registerMetrics();

        // The Resources read-model backfill (#292), the entrance signing
        // key's own lifecycle command (#287), the hub window sweep
        // (D-HUB-01, scheduled in registerSchedule()) and the presence
        // replay behind it (the rollout step and the repair, docs/operations.md),
        // and the repair for a ticket lock its origin forgot (ADR-0085, #596);
        // see each command.
        $this->commands([
            AnnounceAdmissionOwnershipCommand::class,
            CloseExpiredPresenceWindowsCommand::class,
            ExpireLabelJobsCommand::class,
            NormalizeCrewTicketsCommand::class,
            ReleaseAdmissionLocksCommand::class,
            ReplayPresenceCommand::class,
            RotateEntranceSigningKeyCommand::class,
        ]);
    }

    /**
     * Messaging's `Contracts\AdmittedAudience` (#102), the same inversion as
     * Identity's `BrandAudience` binding: Messaging owns the interface and
     * asks who holds a ticket for an event; this module answers from its own
     * `admissions` table and never hands a model across.
     */
    protected function registerBindings(): void
    {
        $this->app->tag([AdmissionImportSummary::class], 'konventix.import-summary');
        $this->app->bind(AdmittedAudience::class, AdmissionHolderAudience::class);

        // D-AUD-01: Platform's EventAudience asks every tagged contributor.
        $this->app->tag([AdmissionEventAudience::class], EventAudience::TAG);

        // Coupons spec §5: "was checked in at event X" is a door fact, and
        // this module owns the door.
        $this->app->bind(EventAttendance::class, AdmissionEventAttendance::class);

        // D-PLT-23, ADR-0085: "holds a valid ticket" (D-CMP-40) is answered
        // from `admissions`; Platform's TicketHolding asks the tagged one.
        $this->app->tag([AdmissionTicketHolding::class], TicketHolding::TAG);

        // #172: Admission's side of the read-model reconciliation.
        $this->app->tag([AdmissionDriftSource::class], DriftSource::TAG);
    }

    /**
     * The once-per-day hub window (D-HUB-01) ends by the clock, not by an
     * event anybody emits, so a sweep has to notice it. `callAfterResolving`
     * so the scheduler is only built in the role that runs it (the base
     * class hook's own reasoning).
     */
    protected function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Design §4.2: a flip per row plus one event each; a run that falls
            // behind must not stack a second pass and emit twice.
            $schedule->command(CloseExpiredPresenceWindowsCommand::class)->everyMinute()->withoutOverlapping(10);
            // #655: label jobs expire after 30 minutes and are pruned after 30 days.
            $schedule->command(ExpireLabelJobsCommand::class)->everyMinute()->withoutOverlapping(10);
        });
    }

    /**
     * The console desk's budget (attendee-list design §5, #329): sixty
     * check-ins and check-outs a minute per account, well above what one
     * person at a desk can type and far below a script. Named, so it is
     * Admission's own counter rather than the one every unnamed throttle
     * shares; keyed on the account, as Competition's `competition-participant`
     * is, because every route on it is `auth`.
     *
     * The door's name search (entrance PWA design §5.5) has its own budget:
     * thirty a minute per device, a person typing rather than a script
     * walking the alphabet. Both entrance limiters are keyed on the hash of
     * the bearer token: `throttle` runs before EnsureEntranceDevice, so the
     * device is not resolved yet. That is still exactly one bucket per paired
     * device, an unauthenticated request hashes to a bucket of its own and
     * cannot spend another device's budget, and the middleware refuses it
     * afterwards.
     *
     * The pickup mode (ADR-0087 point 6) shares one budget between the lookup
     * and the handover: sixty a minute per device, two calls per guest at a
     * busy pickup point and still nowhere near walking the code space (31^8
     * codes per brand).
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('admission-console-check-in', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('admission-console-check-in:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        RateLimiter::for('admission-entrance-search', fn (Request $request): Limit => Limit::perMinute(30)
            ->by('admission-entrance-search:'.$this->entranceTokenKey($request)));

        RateLimiter::for('admission-entrance-check-in', fn (Request $request): Limit => Limit::perMinute(120)
            ->by('admission-entrance-check-in:'.$this->entranceTokenKey($request)));

        RateLimiter::for('admission-entrance-pickup', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('admission-entrance-pickup:'.$this->entranceTokenKey($request)));
    }

    private function entranceTokenKey(Request $request): string
    {
        return 'token:'.EntranceDevice::hashToken((string) $request->bearerToken());
    }

    /**
     * The brand's badge rules (#759, D-BDG-18): a card on the brand edit page
     * for a viewer who may save it (`platform.manage-brands`, inside the
     * console scope), like the LPPS card.
     */
    protected function registerBrandSettingsCards(): void
    {
        $this->app->make(BrandSettingsCardRegistry::class)->register(
            new BrandSettingsCard(
                component: 'admission/admin/BadgeRulesBrandCard',
                props: static function (Brand $brand): ?array {
                    if (! app(ActionDispatcher::class)->can(SaveBrandBadgeRules::class, $brand)) {
                        return null;
                    }

                    $book = app(BadgeRuleBook::class);
                    $brandId = (string) $brand->getKey();

                    return [
                        'brandId' => $brandId,
                        'rules' => BrandBadgeRulesData::ofRules(
                            $book->rule($brandId, BadgeRule::keyFor(BadgeRule::BRAND)),
                            $book->rule($brandId, BadgeRule::keyFor(BadgeRule::CREW)),
                        )->toArray(),
                    ];
                },
            ),
        );
    }

    /**
     * Admission's metrics (ADR-0059): catalogue entry here, recorder in
     * registerListeners() below.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...AdmissionMetrics::definitions());

        Prometheus::registerCollectorClasses([AdmissionGauges::class]);
    }

    /**
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of(
                'admission.entrance-staff',
                'Entrance Staff',
                Permission::ViewAdmissions,
                Permission::ViewCheckInLog,
                Permission::PrintBadge,
                Permission::AssignHolder,
            ),
            DefaultRole::of(
                'admission.entrance-desk',
                'Entrance Desk',
                Permission::CheckInAttendees,
                Permission::ManageCheckpoints,
                Permission::ManageBadgeRules,
                Permission::ViewCheckInLog,
            ),
        ];
    }

    /**
     * `RegistrationConfirmed` and `RegistrationCancelled` are imported from
     * Registration's `Events\` namespace — the exempted case (ADR-0004); see
     * `IssueAdmissionsOnRegistrationConfirmed`'s docblock and
     * `tests/RegistrationCommerceImportBoundaryTest.php`.
     */
    protected function registerListeners(): void
    {
        // #287: a brand with no entrance signing key cannot issue a single
        // ticket — `IssueAdmissionToken` refuses to sign without one
        // (ADR-0033) — so the first ticket download of every brand was a
        // 500. Idempotent, and the deploy-path backfill
        // (`admission:rotate-signing-key --all`) covers every brand that
        // never passed through `CreateBrand`.
        Event::listen(
            BrandCreated::class,
            MintEntranceSigningKeyOnBrandCreated::class,
        );

        Event::listen(
            RegistrationConfirmed::class,
            IssueAdmissionsOnRegistrationConfirmed::class,
        );

        // The delta counterpart (ADR-0036): grants added to an already-
        // confirmed registration issue exactly those, keyed on the amendment.
        Event::listen(
            RegistrationAmended::class,
            IssueAdmissionsOnRegistrationAmended::class,
        );

        // ADR-0057 point 6: the contractual act ended, so the access rights it
        // produced end with it. This is the only cancellation path into this
        // module — there is deliberately no listener on `PaymentReversed`,
        // because a door that evaluates money is ADR-0005's prohibition.
        Event::listen(
            RegistrationCancelled::class,
            RevokeAdmissionsOnRegistrationCancelled::class,
        );

        // D-REG-15: the act did not end, it got smaller. A plain synchronous
        // listener on purpose — it runs inside `ReduceRegistrationQuantity`'s
        // transaction and throws when fewer admissions are free than the
        // reduction asks for, which rolls the whole reduction back and stops
        // Commerce's queued refund from ever being pushed.
        Event::listen(
            RegistrationQuantityReduced::class,
            RevokeUnitsOnRegistrationQuantityReduced::class,
        );

        // Admission's read model of the two Event facts the door must decide
        // without a network round trip (ADR-0033). Admission may not read
        // Event's models (ADR-0004), so these projections are the only path
        // by which the day calendar and re-entry policy reach the entrance API.
        Event::listen(
            EventDaysChanged::class,
            ProjectEventDaysOnEventDaysChanged::class,
        );

        Event::listen(
            EventReentryPolicyChanged::class,
            ProjectReentryPolicyOnEventReentryPolicyChanged::class,
        );

        // D-STF-01, #661: a person who is crew of an event gets the one crew
        // ticket of the whole event, however they became crew (the list or a
        // shift). Staffing emits, Admission listens, and Staffing never writes
        // here directly.
        Event::listen(
            CrewMemberAdded::class,
            IssueCrewAdmissionOnCrewMemberAdded::class,
        );

        // The reverse contract (#130, #661): a person who is no longer crew
        // loses the ticket, checked in or not.
        Event::listen(
            CrewMemberRemoved::class,
            RevokeCrewAdmissionOnCrewMemberRemoved::class,
        );

        // Admission's read model of a person's display name (design doc
        // §13, 2026-09-11 amendment): the ticket's holder-name fallback needs
        // one, and Admission may not read Identity's `User` model (ADR-0004).
        Event::listen(UserRegistered::class, ProjectPerson::class);
        Event::listen(UserProfileUpdated::class, ProjectPerson::class);

        // Admission's read model of an event's name, slug, schedule and
        // venue (design doc §13, 2026-09-11 amendment "Admission learns event
        // facts"): the ticket's event band needs them, and Admission may not
        // read Event's models (ADR-0004).
        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSummary::class, 'handleDetailsUpdated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);
        Event::listen(VenueAssigned::class, [ProjectEventSummary::class, 'handleVenueAssigned']);
        Event::listen(VenueUpdated::class, [ProjectEventSummary::class, 'handleVenueUpdated']);
        Event::listen(VenueUnassigned::class, [ProjectEventSummary::class, 'handleVenueUnassigned']);

        // D-ADM-10, ADR-0092: the event's closing, from whichever of the
        // three ends it first. Synchronous: a holder change in the very
        // request after the conclusion must already be refused.
        // `event:replay-details --with-state` is the backfill.
        Event::listen(EventConcluded::class, [ProjectEventSummary::class, 'handleConcluded']);
        Event::listen(EventArchived::class, [ProjectEventSummary::class, 'handleArchived']);
        Event::listen(EventCancelled::class, [ProjectEventSummary::class, 'handleCancelled']);

        // The attendee list's ticket type and the registration's status
        // (#329, attendee-list design §3, §4.4). The standing announcement is
        // the backfill, and only a projection may listen to it.
        Event::listen(RegistrationConfirmed::class, [ProjectRegistrationSummary::class, 'handleConfirmed']);
        Event::listen(RegistrationCancelled::class, [ProjectRegistrationSummary::class, 'handleCancelled']);
        // D-CHK-06: summary and seat rows of a purged abandoned checkout.
        Event::listen(RegistrationPurged::class, RemoveRegistrationProjectionsOnRegistrationPurged::class);
        Event::listen(RegistrationStandingAnnounced::class, [ProjectRegistrationSummary::class, 'handleStandingAnnounced']);

        // Which place each admission sits on (#292 §5), off Resources'
        // *confirmed* booking — a hold must never reach a ticket.
        Event::listen(ResourceBookingConfirmed::class, [ProjectAdmissionSeat::class, 'handleConfirmed']);
        Event::listen(ResourceBookingReleased::class, [ProjectAdmissionSeat::class, 'handleReleased']);
        Event::listen(ResourceBookingStanding::class, [ProjectAdmissionSeat::class, 'handleStanding']);

        // D-ADM-09 (#620): the stations of the events' hall plans, so a door
        // can name the one it stands at from Admission's own read model,
        // keyed by the station id alone. `resources:replay-stations` is the
        // backfill.
        Event::listen(StationChanged::class, ProjectEventStation::class);

        // ADR-0059, #292 §9: holder changes and invitations.
        Event::listen(AdmissionHolderAssigned::class, [RecordHolderMetrics::class, 'handleAssigned']);
        Event::listen(AdmissionHolderUnassigned::class, [RecordHolderMetrics::class, 'handleUnassigned']);
        Event::listen(ClaimLinkIssued::class, [RecordHolderMetrics::class, 'handleIssued']);
        Event::listen(ClaimLinkSent::class, [RecordHolderMetrics::class, 'handleSent']);
        Event::listen(ClaimLinkRevoked::class, [RecordHolderMetrics::class, 'handleRevoked']);

        // D-HUB-01: an accepted scan at the door is what admits the holder
        // to the live hub; the presence row and the participant events
        // Platform and Community consume come from here alone.
        Event::listen(
            AdmissionCheckedIn::class,
            ProjectPresenceOnAdmissionCheckedIn::class,
        );

        // #655, D-BDG-01: the first check-in of a visitor queues their label.
        Event::listen(AdmissionCheckedIn::class, QueueLabelOnFirstCheckIn::class);

        Event::listen(
            AdmissionCheckInCancelled::class,
            ProjectPresenceOnAdmissionCheckInCancelled::class,
        );

        // #655: the label waiting for a visitor whose entry was undone is void.
        Event::listen(AdmissionCheckInCancelled::class, ExpireFirstLabelOnCheckInCancelled::class);

        // D-HUB-01, design §4.2: access ends with the event or with the
        // ticket. A closed event empties every row of it; a revoked
        // admission ends only its holder's — or hands the row to another
        // admission of theirs that still stands. Both queued after commit,
        // like the projection above.
        Event::listen(EventConcluded::class, [EndHubAccessOnEventClosed::class, 'handleConcluded']);
        Event::listen(EventCancelled::class, [EndHubAccessOnEventClosed::class, 'handleCancelled']);
        Event::listen(AdmissionRevoked::class, EndHubAccessOnAdmissionRevoked::class);

        // D-ADM-08, ADR-0085: ticket locks. Another module asks and gives up
        // through Platform's request events; a revocation releases whatever
        // the admission held. All three synchronous: the lock must exist the
        // moment the request returns, and its release belongs to the
        // revocation's own commit.
        Event::listen(AdmissionLockRequested::class, LockAdmissionOnLockRequested::class);
        Event::listen(AdmissionLockReleased::class, ReleaseAdmissionLocksOnLockReleased::class);
        Event::listen(AdmissionRevoked::class, ReleaseLocksOnAdmissionRevoked::class);
        Event::listen(AdmissionLocked::class, [RecordLockMetrics::class, 'handleLocked']);
        Event::listen(AdmissionUnlocked::class, [RecordLockMetrics::class, 'handleUnlocked']);

        // ADR-0059, D-HUB-01: hub admissions and endings, by outcome.
        Event::listen(ParticipantAdmitted::class, [RecordPresenceMetrics::class, 'handleAdmitted']);
        Event::listen(ParticipantHubAccessEnded::class, [RecordPresenceMetrics::class, 'handleEnded']);

        // ADR-0059, #329: check-ins written from the operator console, by
        // outcome. The audit entry off the same event is Compliance's own
        // wildcard subscriber (ConsoleCheckInRecorded and, for the #328 undo,
        // AdmissionCheckInCancelled are AuditableEvents).
        Event::listen(ConsoleCheckInRecorded::class, RecordConsoleCheckInMetrics::class);
        Event::listen(AdmissionCheckInCancelled::class, RecordCheckInCancelledMetrics::class);

        // Admission's own metric (ADR-0059, design doc §9): the one
        // rejection reason among CheckInRejected's nine that answers
        // whether §5's enforcement is rejecting real people.
        Event::listen(
            CheckInRejected::class,
            RecordAdmissionTokenMetrics::class,
        );

        // design doc §13, 2026-09-11 amendment "a registration-derived
        // admission is anonymous today": backfills `buyer_user_id` on
        // admissions that predate it. Only ever null -> value, never
        // overwrites a set one (FillBuyerOnRegistrationOwnershipAnnounced's
        // own whereNull guard) — this is the only listener this narrow
        // event may ever have (see the event's own docblock).
        Event::listen(
            RegistrationOwnershipAnnounced::class,
            FillBuyerOnRegistrationOwnershipAnnounced::class,
        );

        // #285: an account merge moves tickets, claimed links and presence
        // to the survivor inside the merge transaction. Ungated.
        Event::listen(
            AccountsMerged::class,
            MoveAdmissionDataOnAccountsMerged::class,
        );

        // #699: check-ins and presence rows age on the event's clock. Off
        // until an operator creates a rule per category in the Compliance
        // console; `compliance:retention-report` counts first.
        Event::listen(RetentionPeriodElapsed::class, PruneCheckIns::class);
        Event::listen(RetentionPeriodElapsed::class, PruneEventPresence::class);
        $retention = $this->app->make(RetentionCategoryRegistry::class);
        $retention->register(PruneCheckIns::CATEGORY, RetentionClockStart::EventConcluded, PruneCheckIns::class, 24);
        $retention->register(PruneEventPresence::CATEGORY, RetentionClockStart::EventConcluded, PruneEventPresence::class, 3);
    }

    /**
     * The participant's own, in the account menu (design §7). The entry
     * names the Query of its page (ADR-0015 step 2, addendum §3.5):
     * `HeldAdmissionsQuery` declares `Capability::Authenticated`, so every
     * signed-in person sees it — the same visibility the entry had without
     * a `permission` — and ownership is the Query's own filter.
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'admission',
                label: 'My tickets',
                url: '/my/tickets',
                icon: 'qr-code',
                order: 11,
                query: HeldAdmissionsQuery::class,
                area: NavigationItem::AREA_ACCOUNT,
            ),
        );
    }

    /**
     * Tickets across events in the console search (#677, ADR-0099), read
     * through `AttendeeSearchQuery` under the attendee list's capability.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new TicketSearchSource);
    }

    /**
     * The account page's counted line for this module (#800).
     */
    protected function registerAccountFootprints(AccountFootprints $registry): void
    {
        $registry->add(new TicketFootprintSource);
    }

    /**
     * The first thing an admitted participant wants on the day (D-HUB-05)
     * is a way to their ticket, not the ticket itself: the operator decided
     * 2026-09-24 (#341) that no QR sits on the hub at all — a code
     * everybody standing around can see is unsafe, and a plain link to the
     * ticket page is not a card. Registered unconditionally at boot like
     * the navigation entry above — `HubRegistry` gates by module activation
     * and viewer capability when the hub renders (ADR-0003), and this
     * module is Core, so the gate is a formality it still goes through.
     *
     * No `permission`, and none is missing: the link is built from the
     * member's *own* hub access, which is not a capability anybody can be
     * granted — the same reasoning `registerNavigation()` gives above.
     *
     * `static fn`, and `MyTicketLink` resolved inside it: the registry is a
     * singleton that outlives the request under Octane, and a closure
     * capturing `$this` would pin this provider — with its container — in
     * the worker's memory (`.ai/rules/providers.md`). `SlotRegistry`'s
     * ticket-manager contribution below is the same shape.
     */
    protected function registerHub(): void
    {
        $this->app->make(HubRegistry::class)->add(new HubLink(
            module: 'admission',
            key: 'admission.my-ticket-link',
            label: 'My ticket',
            url: static fn (ActiveEventData $event, Authenticatable $user): ?string => app(MyTicketLink::class)($event, $user),
            icon: 'ticket',
            order: 10,
        ));
    }

    /**
     * Contributes the `admission/EventStatsCard` card to Event's
     * `event.admin.dashboard` UI slot (ADR-0003 enforcement point 3,
     * docs/decisions/0003). The component fetches its own numbers from
     * `AdmissionStatsController` — Event never queries this module's models
     * directly.
     */
    /**
     * The claim-link invitation (#292 §4.6, #16 point 1): sending is
     * Messaging's concern, this module only declares what its mail says.
     * Every directive on its own line (`.ai/rules/app-modules-src.md`).
     *
     * The inviter is named by handle (ADR-0065, D-IDP-15) — `'@'.$…` in
     * the expression, since `@{{ … }}` would be Blade's own escape and
     * print the braces. Without a handle the mail names nobody and says
     * "the organizer" instead.
     */
    protected function registerMessageTemplates(): void
    {
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: SendClaimLink::TEMPLATE_KEY,
            subjects: [
                'de' => 'Ein Ticket wartet auf dich',
                'en' => 'A ticket is waiting for you',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($managerHandle)
                    <p>{{ $managerHandle }} hat ein Ticket für dich reserviert.</p>
                    @else
                    <p>Die Veranstalter haben ein Ticket für dich reserviert.</p>
                    @endif
                    @if ($eventName)
                    <p>Veranstaltung: {{ $eventName }}</p>
                    @endif
                    <p>Um es auf deinen Namen zu übernehmen, logge dich ein oder lege ein Konto an und bestätige dann:</p>
                    <p><a href="{{ $claimUrl }}">Ticket übernehmen</a></p>
                    <p>Der Link gilt bis {{ $expiresAt }} und nur für diese E-Mail-Adresse.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($managerHandle)
                    <p>{{ $managerHandle }} has reserved a ticket for you.</p>
                    @else
                    <p>The organizer has reserved a ticket for you.</p>
                    @endif
                    @if ($eventName)
                    <p>Event: {{ $eventName }}</p>
                    @endif
                    <p>To put it in your name, sign in or create an account, then confirm:</p>
                    <p><a href="{{ $claimUrl }}">Claim your ticket</a></p>
                    <p>The link is valid until {{ $expiresAt }} and only for this e-mail address.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'eventName' => 'SXLan 2027',
                'managerHandle' => '@ada',
                'role' => 'visitor',
                'claimUrl' => 'https://example.test/admissions/claim/abc123',
                'expiresAt' => '28.08.2026 18:00',
            ],
        ));
    }

    protected function registerSlots(): void
    {
        $slots = $this->app->make(SlotRegistry::class);

        $slots->add(
            slot: 'event.admin.dashboard',
            module: 'admission',
            component: 'admission/EventStatsCard',
            props: [],
            order: 20,
        );

        // The ticket manager (#292 §4.5, #16): one row per admission the
        // registration granted, with the holder, the live invitation and
        // the seat — and the download of the buyer's combined file. Absent
        // (`manager: null`) when the registration granted no admissions, or
        // every one has been revoked — `SeatSummarySlot`'s idiom on this
        // same slot. `static`: SlotRegistry is a singleton that outlives the
        // request under Octane, and a closure capturing `$this` would pin
        // this provider in memory with it; the builder is resolved per call
        // for the same reason.
        $slots->add(
            slot: 'registration.mine.show',
            module: 'admission',
            component: 'admission/TicketManagerSlot',
            props: static fn (array $context): array => [
                'manager' => app(BuildTicketManager::class)
                    ->handle($context['registrationId'], (string) auth()->id())
                    ?->toArray(),
            ],
            order: 30,
        );
    }

    /**
     * Admissions stay; the invitation addresses this module stored itself do
     * not (ADR-0004: Compliance orchestrates, this module touches its rows).
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new AdmissionGdprHandler);
    }

    /**
     * Admission's console-dashboard cards (#515, step-2 addendum §4): guests
     * checked in today at a running next event (live) and the turnout of
     * the events that ended in the period (cached). Both need
     * `admission.view-admissions` through their Query — the Entrance Desk
     * role does not hold it and sees neither.
     */
    protected function registerDashboardCards(DashboardCards $cards): void
    {
        $cards->add(new DashboardCard(
            key: 'admission.checked-in',
            module: 'admission',
            zone: DashboardCard::ZONE_NEXT_EVENT,
            component: 'admission/dashboard/CheckedInCard',
            endpoint: 'admin.dashboard.admission.checked-in',
            query: EventAdmissionStatsQuery::class,
            order: 40,
        ));

        $cards->add(new DashboardCard(
            key: 'admission.turnout',
            module: 'admission',
            zone: DashboardCard::ZONE_TRENDS,
            component: 'admission/dashboard/TurnoutCard',
            endpoint: 'admin.dashboard.admission.turnout',
            query: TurnoutQuery::class,
            order: 40,
        ));
    }

    /**
     * D-MCP-05 (ADR-0096): the planning half of this module's `/v1` endpoints
     * as MCP tools (#684). The scan, pairing a door device, station
     * enrolment, claim links and label jobs have neither endpoint nor tool.
     *
     * Hints: a rename and the door checks replace what is stored, and a
     * delete removes, so those are destructive; a create is neither. The
     * three reads that name people carry `personalData`.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('get_admission_stats', 'admission', 'api.v1.events.admission-stats', 'Ticket counts per state and checked in of issued for an event'),
            new McpToolSpec('list_attendees', 'admission', 'api.v1.events.attendees.index', 'List the tickets of an event with holder, seat and check-in state', 'Paged with page and limit; follow links.next.', personalData: true),
            new McpToolSpec('get_ticket', 'admission', 'api.v1.events.tickets.show', 'Show one ticket with its holder and check-in history', personalData: true),
            new McpToolSpec('list_check_ins', 'admission', 'api.v1.events.check-in-log.index', 'The check-in log of an event, newest first', personalData: true),
            new McpToolSpec('list_checkpoints', 'admission', 'api.v1.events.checkpoints.index', 'List the door checkpoints of an event with their lanes'),
            new McpToolSpec('create_checkpoint', 'admission', 'api.v1.events.checkpoints.store', 'Add a door checkpoint to an event', 'Live doors pick it up with their next sync.'),
            new McpToolSpec('update_checkpoint', 'admission', 'api.v1.events.checkpoints.update', 'Change a door\'s name, pickup switch and station', 'Send the whole form: a station left out is cleared.', true, true),
            new McpToolSpec('delete_checkpoint', 'admission', 'api.v1.events.checkpoints.destroy', 'Delete a door that has no devices, check-ins or label stations', null, true, true),
            new McpToolSpec('create_checkpoint_lane', 'admission', 'api.v1.events.checkpoints.lanes.store', 'Add a lane to a door'),
            new McpToolSpec('update_checkpoint_lane', 'admission', 'api.v1.events.checkpoints.lanes.update', 'Rename a lane', null, true, true),
            new McpToolSpec('delete_checkpoint_lane', 'admission', 'api.v1.events.checkpoints.lanes.destroy', 'Delete a lane', 'Its scanners and label stations fall back to the whole door.', true, true),
            new McpToolSpec('get_door_checks', 'admission', 'api.v1.events.door-checks.show', 'Show the door checks every guest is asked about at an event'),
            new McpToolSpec('set_door_checks', 'admission', 'api.v1.events.door-checks.update', 'Replace the door checks of an event', 'Replaces the whole list: a check left out is removed. Read it first, send existing checks with their key and new ones without.', true, true),
        );
    }
}
