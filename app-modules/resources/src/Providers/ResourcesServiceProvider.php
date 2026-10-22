<?php

declare(strict_types=1);

namespace Konventix\Resources\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Event;
use Konventix\Admission\Events\AdmissionHolderAssigned;
use Konventix\Admission\Events\AdmissionHolderUnassigned;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Competition\Events\CompetitionAnnounced;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionCreated;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionStarted;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Competition\Events\EntrantAnnounced;
use Konventix\Competition\Events\EntrantCheckedIn;
use Konventix\Competition\Events\EntrantRegistered;
use Konventix\Competition\Events\EntrantUpdated;
use Konventix\Competition\Events\EntrantWithdrawn;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventSeatNamesPolicyChanged;
use Konventix\Event\Events\EventVenuesReplayed;
use Konventix\Event\Events\VenueAssigned;
use Konventix\Event\Events\VenueUnassigned;
use Konventix\Event\Events\VenueUpdated;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\UserAnonymized;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Dashboard\AttentionRegistry;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Hub\HubLink;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Seating\RowSeating;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Registration\Events\RegistrationAmended;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationQuantityReduced;
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Resources\Blocks\PublicSeatplanBlock;
use Konventix\Resources\Console\AssignPlaceCommand;
use Konventix\Resources\Console\ExpireResourceHoldsCommand;
use Konventix\Resources\Console\PlanExportCommand;
use Konventix\Resources\Console\PlanImportCommand;
use Konventix\Resources\Console\ProbeSeatRace;
use Konventix\Resources\Console\ReplaySeatsCommand;
use Konventix\Resources\Console\ReplayStationsCommand;
use Konventix\Resources\Dashboard\ResourcesAttention;
use Konventix\Resources\Data\CategoryData;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\PlanSaved;
use Konventix\Resources\Events\PlanSaveRefused;
use Konventix\Resources\Events\ResourceBookingConfirmed;
use Konventix\Resources\Events\ResourceBookingHeld;
use Konventix\Resources\Events\ResourceBookingRefused;
use Konventix\Resources\Events\ResourceBookingReleased;
use Konventix\Resources\Events\RowHoldRecorded;
use Konventix\Resources\Gdpr\ResourcesGdprHandler;
use Konventix\Resources\Imports\ResourcesImportSummary;
use Konventix\Resources\Listeners\ForgetAnonymizedSeatPerson;
use Konventix\Resources\Listeners\FulfilClaimsOnRegistrationAmended;
use Konventix\Resources\Listeners\FulfilClaimsOnRegistrationAwaitingDeferredSettlement;
use Konventix\Resources\Listeners\FulfilClaimsOnRegistrationConfirmed;
use Konventix\Resources\Listeners\Metrics\RecordBookingMetrics;
use Konventix\Resources\Listeners\Metrics\RecordPlanMetrics;
use Konventix\Resources\Listeners\Metrics\RecordRowHoldMetrics;
use Konventix\Resources\Listeners\MoveResourcesDataOnAccountsMerged;
use Konventix\Resources\Listeners\ProjectAdmission;
use Konventix\Resources\Listeners\ProjectCompetition;
use Konventix\Resources\Listeners\ProjectCompetitionEntrant;
use Konventix\Resources\Listeners\ProjectEventVenue;
use Konventix\Resources\Listeners\ProjectEventWindow;
use Konventix\Resources\Listeners\ProjectSeatPerson;
use Konventix\Resources\Listeners\ReduceSeatClaimOnRegistrationQuantityReduced;
use Konventix\Resources\Listeners\ReleaseBookingOnAdmissionRevoked;
use Konventix\Resources\Listeners\ReleaseBookingsOnRegistrationCancelled;
use Konventix\Resources\Listeners\ReleaseBookingsOnRegistrationRejected;
use Konventix\Resources\Metrics\ResourcesGauges;
use Konventix\Resources\Metrics\ResourcesMetrics;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Observers\InvalidatePublicSeatplan;
use Konventix\Resources\Queries\EventPlanSeatsQuery;
use Konventix\Resources\Queries\MyAdmissionSeatQuery;
use Konventix\Resources\Queries\PlansAdminQuery;
use Konventix\Resources\Queries\PlansViewQuery;
use Konventix\Resources\Queries\ResourceTypesAdminQuery;
use Konventix\Resources\Seating\ResourcesRowSeating;
use Konventix\Resources\Support\BuildRegistrationSeatCard;
use Konventix\Resources\Support\BuildRowGroupForm;
use Konventix\Resources\Support\BuildSeatLocatorSlot;
use Konventix\Resources\Support\BuildSeatSummary;
use Konventix\Resources\Support\BuildTicketSeat;
use Konventix\Resources\Support\HasFreePlaceForClaim;
use Konventix\Resources\Support\SeatingCategoryOptions;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Resources is Pennant-gated: a brand that books nothing switches it off and
 * pays for none of it (ADR-0003).
 *
 * Three listener kinds, gated three ways on purpose. Claim fulfilment
 * short-circuits when the module is off for the brand the payload names —
 * an inactive module must not create bookings. The event-window projection
 * is never gated: a brand switching Resources on mid-event must find the
 * window already projected. The release listeners on cancellation and
 * rejection are never gated either (ADR-0060's explicit ADR-0003
 * exception): a release is safe and idempotent for a brand that switched
 * the module off, and a seat that stays booked for a cancelled
 * registration is the worse failure.
 */
class ResourcesServiceProvider extends ModuleServiceProvider
{
    public static function moduleName(): string
    {
        return 'resources';
    }

    protected function registerBindings(): void
    {
        $this->app->tag([ResourcesImportSummary::class], 'konventix.import-summary');

        // Platform's `Seating\RowSeating` (#612, ADR-0090): a row ticket's
        // submission takes a whole fitting empty row here.
        $this->app->bind(RowSeating::class, ResourcesRowSeating::class);
    }

    /**
     * `parent::boot()` first — routes, listeners, slots, schedule and the
     * GDPR handler come from the base class hooks; the metric catalogue is
     * the one thing the base class has no hook for (ADR-0059).
     */
    public function boot(): void
    {
        parent::boot();

        $this->registerMetrics();
    }

    /**
     * Resources' metrics (ADR-0059): catalogue entries here, recorders in
     * registerListeners(), gauges in ResourcesGauges. The host never learns
     * these names.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...ResourcesMetrics::definitions());

        Prometheus::registerCollectorClasses([ResourcesGauges::class]);
    }

    /**
     * The public seat plan (D-RES-07): Resources registers its own block
     * type (ADR-0003); Platform keeps no list. Gateable like the module — a
     * brand with Resources off neither offers nor renders it.
     */
    protected function registerBlockTypes(): void
    {
        $this->app->make(BlockRegistry::class)->register(new PublicSeatplanBlock);
    }

    /**
     * Resources' console-dashboard card (#524, addendum §4): the next event's
     * places booked / held / free and the seats still without a place, live.
     * Offered only to whoever may run `EventPlanSeatsQuery`
     * (`resources.view-resources`), and only for a brand with the module on.
     */
    protected function registerDashboardCards(DashboardCards $cards): void
    {
        $cards->add(new DashboardCard(
            key: 'resources.seats',
            module: 'resources',
            zone: DashboardCard::ZONE_NEXT_EVENT,
            component: 'resources/dashboard/SeatsCard',
            endpoint: 'admin.dashboard.resources.seats',
            query: EventPlanSeatsQuery::class,
            order: 30,
        ));
    }

    /** Resources' line in the "needs attention" list (#524): claims without a place. */
    protected function registerAttentionProviders(AttentionRegistry $registry): void
    {
        $registry->add(new ResourcesAttention);
    }

    /**
     * ADR-0045, design §9.1: two starting points per brand. The planner
     * builds and publishes hall plans and may reseat; the desk only books
     * and releases on somebody's behalf. `permissions:sync` materializes
     * both for every brand with the module on and never rewrites a role an
     * operator has since edited.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of(
                'resources.planner',
                'Planner',
                Permission::ViewResources,
                Permission::ManageResourceTypes,
                Permission::ManagePlans,
                Permission::BookOnBehalf,
                Permission::ReleaseBookings,
            ),
            DefaultRole::of(
                'resources.desk',
                'Resource Desk',
                Permission::ViewResources,
                Permission::BookOnBehalf,
                Permission::ReleaseBookings,
            ),
        ];
    }

    /**
     * Design §8.1: the console screens, in the operator area (ADR-0029) —
     * categories, the plan list and, F3b, the organiser's plan view. Admin
     * entries carry no brand gate — there is no brand on that host — so the
     * capability is the only filter; the registry applies it at render time.
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'resources',
                label: 'Categories',
                url: '/admin/resource-types',
                icon: 'tags',
                order: 40,
                query: ResourceTypesAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            new NavigationItem(
                module: 'resources',
                label: 'Seating plans',
                url: '/admin/plans',
                icon: 'armchair',
                order: 41,
                query: PlansAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            // F3b (D-RES-04): the organiser's read-only plan view, open to
            // `view-resources` — the Resource Desk role has no "Seating plans".
            new NavigationItem(
                module: 'resources',
                label: 'Plan view',
                url: '/admin/seating/plan',
                icon: 'eye',
                order: 42,
                query: PlansViewQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );
    }

    /**
     * "My seat" on the live hub (D-HUB-05): a link, not a card —
     * the seat picker is a page of its own (#292 §6.4) and there is
     * nothing about a seat worth restating beside the ticket.
     *
     * The URL is a closure because it names the member's *admission*, which
     * is a fact about the running event and cannot be known at boot; the
     * registry resolves it per request. `static`, and the route built
     * inside: `HubRegistry` is a singleton that outlives the request under
     * Octane and would otherwise pin this provider (`.ai/rules/providers.md`).
     *
     * No `permission`: the picker authorises on the claim row behind the
     * admission (see `routes/web/resources.php`), which is ownership, not a
     * capability anybody can be granted. The module *is* gateable, so a
     * brand without seating never sees the link — `HubRegistry` applies
     * that gate itself (ADR-0003).
     *
     * The closure answers null — and the link withdraws itself (`HubLink`)
     * — when this member has no seat claim behind the admission. That is
     * not an edge case: a crew admission has no `registration_id` and
     * therefore never a claim, and a registration whose seats nobody
     * claimed has none either. The picker's own answer for all of them is
     * a 404, so offering the link at all was offering a dead end. Asking
     * the same Query the controller asks (`MyAdmissionSeatQuery`, as the
     * member) is what keeps the two from drifting apart.
     */
    protected function registerHub(): void
    {
        $this->app->make(HubRegistry::class)->add(new HubLink(
            module: 'resources',
            key: 'resources.my-seat',
            label: 'My seat',
            url: static fn (ActiveEventData $event, Authenticatable $user): ?string => app(ActionDispatcher::class)
                ->as(Actor::fromPrincipal($user))
                ->query(MyAdmissionSeatQuery::class, $event->admissionId)
                ->exists()
                    ? route('resources.admission-seat.show', $event->admissionId, absolute: false)
                    : null,
            icon: 'armchair',
            order: 10,
        ));
    }

    /**
     * Design §9.2 / §9.3: the type editor's seating fields. Registration
     * hands over the slot and `{ eventId }`; what comes back — the event's
     * categories as `CategoryData`, each carrying its **bookable** place
     * count (published, not blocked, not deleted — `Resource::scopeBookable()`,
     * the same figure the category console labels "Bookable places", design
     * §12b / #282) — is this module's business, resolved by closure at
     * render time under the brand the caller set. The count travels beside
     * the category rather than on `CategoryData` itself, because that class
     * also shapes the registrant-facing picker (S5), which has no business
     * showing an operator a quota-sizing number. Module `resources` and no
     * `feature`: the module's own Pennant feature is the gate (§2).
     *
     * `static` on purpose: `SlotRegistry` is a singleton that outlives the
     * request under Octane, and a closure capturing `$this` would pin this
     * provider with it.
     *
     * Slice S5 (design §7.4) adds `registration.mine.show`: Registration
     * hands over a registration id it has already checked belongs to the
     * reader; this closure answers with the claim's state, its place refs
     * and — 2026-09-10 batch amendment, ahead of §12b/#282's quota
     * mechanism — `HasFreePlaceForClaim`'s read of whether the claim's
     * categories currently have anything free. The picker does not read
     * this Action (corrected 2026-09-10, fix-wave item 2, #278): it derives
     * its own "nothing free" banner live from polled availability instead,
     * so the two surfaces answer over different row sets and are not
     * guaranteed to agree — see `HasFreePlaceForClaim`'s docblock. Reads
     * nothing of Registration's (ADR-0004).
     */
    protected function registerSlots(): void
    {
        $slots = $this->app->make(SlotRegistry::class);

        // The Event dashboard's seating card (#92): fetches its own numbers
        // from `PlanStatsController` and renders nothing without
        // `ViewResources` or without a published plan.
        $slots->add(
            slot: 'event.admin.dashboard',
            module: 'resources',
            component: 'resources/EventSeatsCard',
            props: [],
            order: 40,
        );

        $slots->add(
            slot: 'registration.type-editor.seating-fields',
            module: 'resources',
            component: 'resources/SeatingGrantFields',
            props: static fn (array $context): array => app(SeatingCategoryOptions::class)->forTypeEditor($context['eventId']),
            order: 10,
        );

        // Design §12b/#282: the quota form's category select. A quota is
        // brand-owned but not event-owned (SPEC.md "Owns" — Quota may be
        // referenced by types across more than one event), so this lists
        // every category of the brand rather than one event's — resolved
        // with the quota's own brand in context the same way
        // `QuotaAdminController` resolves the seating-fields slot above,
        // and carrying `eventName` because two categories of the same
        // brand's different events may share a name. No component actually
        // renders this contribution's `component` field; only its `props`
        // feed the console's own native select, the same way the
        // `bookablePlaces` figure above rides beside `CategoryData` without
        // being part of it.
        $slots->add(
            slot: 'registration.quota-form.categories',
            module: 'resources',
            component: 'resources/CategoryOptions',
            props: static fn (): array => app(SeatingCategoryOptions::class)->forQuotaForm(),
            order: 10,
        );

        $slots->add(
            slot: 'registration.mine.show',
            module: 'resources',
            component: 'resources/SeatSummarySlot',
            props: static fn (array $context): array => [
                'summary' => app(BuildSeatSummary::class)->handle($context['registrationId'])?->toArray(),
            ],
            order: 20,
        );

        // The group name of a row ticket's row (ADR-0090, D-RES-14), on the
        // same page: present for the registrant of a row ticket only.
        $slots->add(
            slot: 'registration.mine.show',
            module: 'resources',
            component: 'resources/RowGroupNameSlot',
            props: static fn (array $context): array => [
                'group' => app(BuildRowGroupForm::class)->handle($context['registrationId'])?->toArray(),
            ],
            order: 21,
        );

        // The console's registration page (#279): the seats the registration
        // holds, moved and released by the orga. `null` card = no live claim.
        // The caller resolves the slot with the registration's brand in
        // context, so the module gate above sees it.
        $slots->add(
            slot: 'registration.admin.show',
            module: 'resources',
            component: 'resources/RegistrationSeatCard',
            props: static fn (array $context): array => [
                'card' => app(BuildRegistrationSeatCard::class)
                    ->handle($context['registrationId'], $context['brandId'])
                    ?->toArray(),
            ],
            order: 10,
        );

        // The ticket page (#292 §6.4): the way into the per-ticket picker,
        // offered only when this viewer may act on the ticket's claim —
        // `MyAdmissionSeatQuery` is the whole decision, and null means the
        // slot renders nothing. Reads nothing of Admission's tables: the
        // admission comes from this module's own read model.
        $slots->add(
            slot: 'admission.ticket.show',
            module: 'resources',
            component: 'resources/TicketSeatSlot',
            props: static fn (array $context): array => [
                'seat' => app(BuildTicketSeat::class)->handle($context['admissionId'])?->toArray(),
            ],
            order: 10,
        );

        // The check-in desks (F3c, D-RES-04): Admission's Einlass → Check-in
        // page and Competition's check-in list carry a slot each, and the
        // host binds the tickets or the people it has selected. The panel
        // fetches the places and the plan from this module's own endpoints
        // (ADR-0004); the props only say whether to draw anything at all.
        $slots->add(
            slot: 'admission.entrance.check-in',
            module: 'resources',
            component: 'resources/SeatLocatorPanel',
            props: static fn (array $context): array => app(BuildSeatLocatorSlot::class)->handle($context, 'admission', 'admission-desk'),
            order: 10,
        );

        $slots->add(
            slot: 'competition.desk.check-in',
            module: 'resources',
            component: 'resources/SeatLocatorPanel',
            props: static fn (array $context): array => app(BuildSeatLocatorSlot::class)->handle($context, 'user', 'competition-desk'),
            order: 10,
        );
    }

    protected function registerListeners(): void
    {
        Event::listen(
            RegistrationConfirmed::class,
            FulfilClaimsOnRegistrationConfirmed::class,
        );

        // ADR-0071 point 4: a registration awaiting a deferred settlement
        // picks its place now; confirmation later adds nothing.
        Event::listen(
            RegistrationAwaitingDeferredSettlement::class,
            FulfilClaimsOnRegistrationAwaitingDeferredSettlement::class,
        );

        Event::listen(
            RegistrationAmended::class,
            FulfilClaimsOnRegistrationAmended::class,
        );

        Event::listen(RegistrationCancelled::class, ReleaseBookingsOnRegistrationCancelled::class);

        // D-REG-15: a partial cancellation. The entitlement shrinks by the
        // places the removed units were worth and gives its surplus
        // bookings back — never the whole claim, which is what a
        // cancellation does. Ungated for the same reason the two releases
        // above are.
        Event::listen(RegistrationQuantityReduced::class, ReduceSeatClaimOnRegistrationQuantityReduced::class);
        Event::listen(RegistrationRejected::class, ReleaseBookingsOnRegistrationRejected::class);

        Event::listen(EventCreated::class, [ProjectEventWindow::class, 'handleCreated']);
        Event::listen(EventRescheduled::class, [ProjectEventWindow::class, 'handleRescheduled']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventWindow::class, 'handleDetailsUpdated']);

        // Whether the event may be named on a public page (D-RES-07), the
        // projection of Event's listing rule — ungated like the window.
        Event::listen(EventAnnounced::class, [ProjectEventWindow::class, 'handleAnnounced']);
        Event::listen(EventPublished::class, [ProjectEventWindow::class, 'handlePublished']);
        Event::listen(EventArchived::class, [ProjectEventWindow::class, 'handleArchived']);

        // Names on the public seat plan (ADR-0089): the event's switch, the
        // person's opt-in and handle, and their erasure — all ungated read
        // models, and each drops the plan's cached answer when it changes.
        Event::listen(EventSeatNamesPolicyChanged::class, [ProjectEventWindow::class, 'handleSeatNamesPolicyChanged']);
        Event::listen(UserProfileUpdated::class, [ProjectSeatPerson::class, 'handle']);
        Event::listen(UserAnonymized::class, ForgetAnonymizedSeatPerson::class);

        // The public seat plan's cached answer (D-RES-07), in the event's
        // `seating:{event}` scope: a plan or a category written drops it.
        Plan::observe(InvalidatePublicSeatplan::class);
        ResourceType::observe(InvalidatePublicSeatplan::class);

        // The event's venues, for the plan dialog's venue select (#378).
        Event::listen(VenueAssigned::class, [ProjectEventVenue::class, 'handleAssigned']);
        Event::listen(VenueUnassigned::class, [ProjectEventVenue::class, 'handleUnassigned']);
        Event::listen(VenueUpdated::class, [ProjectEventVenue::class, 'handleUpdated']);
        Event::listen(EventVenuesReplayed::class, [ProjectEventVenue::class, 'handleReplayed']);

        // Admissions, for the seat-per-ticket picker (#292 §6.1). Ungated:
        // a read model stays current whether or not a brand seats anybody.
        Event::listen(AdmissionIssued::class, [ProjectAdmission::class, 'handleIssued']);
        Event::listen(AdmissionHolderAssigned::class, [ProjectAdmission::class, 'handleHolderAssigned']);
        Event::listen(AdmissionHolderUnassigned::class, [ProjectAdmission::class, 'handleHolderUnassigned']);
        Event::listen(AdmissionRevoked::class, [ProjectAdmission::class, 'handleRevoked']);
        Event::listen(AdmissionOwnershipAnnounced::class, [ProjectAdmission::class, 'handleOwnershipAnnounced']);
        // Ungated like the other release listeners (#292 §6.5).
        Event::listen(AdmissionRevoked::class, ReleaseBookingOnAdmissionRevoked::class);

        // Competitions and their entries, for the plan view's team and status
        // overlays (F3d, D-RES-05). Ungated read models, like the admissions:
        // `competition:announce-competitions` / `competition:announce-entrants`
        // backfill them.
        Event::listen(CompetitionCreated::class, [ProjectCompetition::class, 'handleCreated']);
        Event::listen(CompetitionPublished::class, [ProjectCompetition::class, 'handlePublished']);
        Event::listen(CompetitionDetailsChanged::class, [ProjectCompetition::class, 'handleDetailsChanged']);
        Event::listen(CompetitionUnpublished::class, [ProjectCompetition::class, 'handleUnpublished']);
        Event::listen(CompetitionStarted::class, [ProjectCompetition::class, 'handleStarted']);
        Event::listen(CompetitionFinished::class, [ProjectCompetition::class, 'handleFinished']);
        Event::listen(CompetitionCancelled::class, [ProjectCompetition::class, 'handleCancelled']);
        Event::listen(CompetitionAnnounced::class, [ProjectCompetition::class, 'handleAnnounced']);
        Event::listen(EntrantRegistered::class, [ProjectCompetitionEntrant::class, 'handleRegistered']);
        Event::listen(EntrantUpdated::class, [ProjectCompetitionEntrant::class, 'handleUpdated']);
        Event::listen(EntrantCheckedIn::class, [ProjectCompetitionEntrant::class, 'handleCheckedIn']);
        Event::listen(EntrantWithdrawn::class, [ProjectCompetitionEntrant::class, 'handleWithdrawn']);
        Event::listen(EntrantAnnounced::class, [ProjectCompetitionEntrant::class, 'handleAnnounced']);

        // ADR-0059: Resources' own metrics, from its own events.
        Event::listen(
            [ResourceBookingHeld::class, ResourceBookingConfirmed::class, ResourceBookingReleased::class, ResourceBookingRefused::class],
            RecordBookingMetrics::class,
        );
        Event::listen([PlanSaved::class, PlanSaveRefused::class], RecordPlanMetrics::class);
        Event::listen(RowHoldRecorded::class, RecordRowHoldMetrics::class);

        // #285: claims, seating tickets and operator-held places follow an
        // account merge, inside the merge transaction. Ungated.
        Event::listen(AccountsMerged::class, MoveResourcesDataOnAccountsMerged::class);
    }

    /**
     * The hold sweep. Scheduled here rather than in a central kernel —
     * module wiring never goes into a central provider (ADR-0003).
     * Registered explicitly: modular discovers nothing under a module's
     * `src/Console`, and a sweep that silently failed to register would
     * look like "no holds ever lapse" rather than like a bug.
     */
    protected function registerSchedule(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ExpireResourceHoldsCommand::class, PlanImportCommand::class, PlanExportCommand::class, AssignPlaceCommand::class, ProbeSeatRace::class, ReplaySeatsCommand::class, ReplayStationsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // `withoutOverlapping()` (Commerce's sweeps use the same guard):
            // the chunked read has no row lock, so a run that falls behind a
            // backlog — or a manual run colliding with the scheduled one —
            // must not stack a second pass on top of the first's, which
            // would let both select the same lapsed row and both emit
            // `ResourceBookingReleased` for it.
            $schedule->command(ExpireResourceHoldsCommand::class)->everyMinute()->withoutOverlapping();
        });
    }

    /**
     * Claims, plan versions and operator reservations point at people; the
     * handler nulls those pointers and exports what they said (ADR-0004:
     * Compliance orchestrates, this module touches its own rows).
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new ResourcesGdprHandler);
    }
}
