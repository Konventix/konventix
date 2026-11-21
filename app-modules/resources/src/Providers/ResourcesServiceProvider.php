<?php

declare(strict_types=1);

namespace Konventix\Resources\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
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
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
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
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Dashboard\AttentionRegistry;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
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
use Konventix\Platform\Seating\RowSeating;
use Konventix\Platform\Seating\SeatCategories;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Registration\Events\RegistrationAmended;
use Konventix\Registration\Events\RegistrationApproved;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationPurged;
use Konventix\Registration\Events\RegistrationQuantityReduced;
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Resources\Blocks\PublicSeatplanBlock;
use Konventix\Resources\Console\AssignPlaceCommand;
use Konventix\Resources\Console\ExpireResourceHoldsCommand;
use Konventix\Resources\Console\PlanExportCommand;
use Konventix\Resources\Console\PlanImportCommand;
use Konventix\Resources\Console\ProbeSeatRace;
use Konventix\Resources\Console\RemindRowSeatsCommand;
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
use Konventix\Resources\Events\RowClaimMoved;
use Konventix\Resources\Events\RowHoldRecorded;
use Konventix\Resources\Events\RowSeatReminderSent;
use Konventix\Resources\Gdpr\ResourcesGdprHandler;
use Konventix\Resources\Imports\ResourcesImportSummary;
use Konventix\Resources\Listeners\ForgetAnonymizedSeatPerson;
use Konventix\Resources\Listeners\FulfilClaimsOnRegistrationAmended;
use Konventix\Resources\Listeners\FulfilClaimsOnRegistrationAwaitingDeferredSettlement;
use Konventix\Resources\Listeners\FulfilClaimsOnRegistrationConfirmed;
use Konventix\Resources\Listeners\Metrics\RecordBookingMetrics;
use Konventix\Resources\Listeners\Metrics\RecordPlanMetrics;
use Konventix\Resources\Listeners\Metrics\RecordRowHoldMetrics;
use Konventix\Resources\Listeners\Metrics\RecordRowMoveMetrics;
use Konventix\Resources\Listeners\Metrics\RecordRowReminderMetrics;
use Konventix\Resources\Listeners\MoveResourcesDataOnAccountsMerged;
use Konventix\Resources\Listeners\NotifyHoldersOnRowClaimMoved;
use Konventix\Resources\Listeners\ProjectAdmission;
use Konventix\Resources\Listeners\ProjectCompetition;
use Konventix\Resources\Listeners\ProjectCompetitionEntrant;
use Konventix\Resources\Listeners\ProjectEventVenue;
use Konventix\Resources\Listeners\ProjectEventWindow;
use Konventix\Resources\Listeners\ProjectRowClaimAwaiting;
use Konventix\Resources\Listeners\ProjectSeatPerson;
use Konventix\Resources\Listeners\ReduceSeatClaimOnRegistrationQuantityReduced;
use Konventix\Resources\Listeners\ReleaseBookingOnAdmissionRevoked;
use Konventix\Resources\Listeners\ReleaseBookingsOnRegistrationCancelled;
use Konventix\Resources\Listeners\ReleaseBookingsOnRegistrationRejected;
use Konventix\Resources\Listeners\RemoveSeatingOnRegistrationPurged;
use Konventix\Resources\Metrics\ResourcesGauges;
use Konventix\Resources\Metrics\ResourcesMetrics;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Observers\InvalidatePublicSeatplan;
use Konventix\Resources\Queries\EventPlanSeatsQuery;
use Konventix\Resources\Queries\MyAdmissionSeatQuery;
use Konventix\Resources\Queries\MyCrewSeatQuery;
use Konventix\Resources\Queries\PlansAdminQuery;
use Konventix\Resources\Queries\PlansViewQuery;
use Konventix\Resources\Queries\ResourceTypesAdminQuery;
use Konventix\Resources\Search\PlanSearchSource;
use Konventix\Resources\Search\ResourceTypeSearchSource;
use Konventix\Resources\Seating\ResourcesRowSeating;
use Konventix\Resources\Seating\ResourcesSeatCategories;
use Konventix\Resources\Support\BuildRegistrationSeatCard;
use Konventix\Resources\Support\BuildRowGroupForm;
use Konventix\Resources\Support\BuildSeatLocatorSlot;
use Konventix\Resources\Support\BuildSeatSummary;
use Konventix\Resources\Support\BuildTicketSeat;
use Konventix\Resources\Support\HasFreePlaceForClaim;
use Konventix\Resources\Support\PublicSeatplanReader;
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

        // Platform's `Seating\SeatCategories` (#803): the crew list's seat column.
        $this->app->bind(SeatCategories::class, ResourcesSeatCategories::class);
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
        $this->configureRateLimiting();
    }

    /**
     * The public seat plan's per-viewer profile links (D-RES-18, ADR-0093): one
     * bucket per signed-in account. A card opening asks once, and the block
     * keeps the answers, so 60 a minute is a person tapping through a hall,
     * not a script walking handles.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('seatplan-profile-links', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('seatplan-profile-links:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));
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
     * Seating plans and categories in the console search (#677).
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new PlanSearchSource);
        $registry->add(new ResourceTypeSearchSource);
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
                shortcut: 'l',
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
     * therefore no claim of its own (its crew seat, if it has one, is found by
     * `MyCrewTicketSeatQuery`, #803), and a registration whose seats nobody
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
            url: static function (ActiveEventData $event, Authenticatable $user): ?string {
                $as = app(ActionDispatcher::class)->as(Actor::fromPrincipal($user));

                // A crew seat wins, whatever ticket the person checked in with
                // (D-CRW-17): a crew member who also holds a guest ticket, a
                // place in a row ticket say, sits where the crew seat is, and
                // that ticket's own picker cannot lead there. The crew seat is
                // the registration-level claim of the crew-seat registration.
                $crewClaim = $as->query(MyCrewSeatQuery::class, $event->eventId)->first();

                if ($crewClaim !== null) {
                    return route('resources.seating.pick', ['registration' => $crewClaim->registration_id], absolute: false);
                }

                return $as->query(MyAdmissionSeatQuery::class, $event->admissionId)->exists()
                    ? route('resources.admission-seat.show', $event->admissionId, absolute: false)
                    : null;
            },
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

        // An ended event's page shows where people sat: the same read-only
        // plan the `public-seatplan` block draws, one per published plan,
        // above the photos. `static fn`, resolving the reader inside: the
        // registry outlives the request and the reader's brand does not.
        $slots->add(
            slot: 'event.landing.after',
            module: 'resources',
            component: 'resources/EventSeatplansSection',
            props: static fn (array $context): array => [
                'plans' => app(PublicSeatplanReader::class)->endedEventPlans((string) $context['eventId']),
            ],
            order: 70,
        );

        // A match page's way to the seat plan with the match's players ringed
        // (#815). Competition declares `competition.match.seats` and shows it
        // to a member of either side only; the context carries the event and
        // the handles on both rosters (what the team pages show anyway). No
        // published plan, no link. `static fn` and route() at render time:
        // the registry outlives the request under Octane.
        $slots->add(
            slot: 'competition.match.seats',
            module: 'resources',
            component: 'resources/MatchSeatplanLink',
            props: static function (array $context): array {
                $eventId = (string) ($context['eventId'] ?? '');
                $handles = array_values(array_filter((array) ($context['handles'] ?? []), is_string(...)));

                if ($eventId === '' || ! app(PublicSeatplanReader::class)->hasListedPlans($eventId)) {
                    return ['url' => null, 'count' => 0];
                }

                return [
                    'url' => route('resources.event-seatplan', ['event_ulid' => $eventId, 'highlight' => implode(',', $handles)], absolute: false),
                    'count' => count($handles),
                ];
            },
            order: 10,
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

        // What a row ticket's registration is still waiting for (#614), for the
        // organiser's list of pending row tickets: ungated read-model upkeep,
        // registered after the fulfilment listeners above so a claim they
        // create for an imported registration exists when these run.
        Event::listen(RegistrationApproved::class, [ProjectRowClaimAwaiting::class, 'handleApproved']);
        Event::listen(RegistrationAwaitingDeferredSettlement::class, [ProjectRowClaimAwaiting::class, 'handleAwaitingDeferred']);
        Event::listen(RegistrationConfirmed::class, [ProjectRowClaimAwaiting::class, 'handleConfirmed']);

        Event::listen(RegistrationCancelled::class, ReleaseBookingsOnRegistrationCancelled::class);

        // D-REG-15: a partial cancellation. The entitlement shrinks by the
        // places the removed units were worth and gives its surplus
        // bookings back — never the whole claim, which is what a
        // cancellation does. Ungated for the same reason the two releases
        // above are.
        Event::listen(RegistrationQuantityReduced::class, ReduceSeatClaimOnRegistrationQuantityReduced::class);
        Event::listen(RegistrationRejected::class, ReleaseBookingsOnRegistrationRejected::class);

        // D-CHK-06: bookings, claims and reminders of a purged abandoned
        // checkout. Ungated, like the releases above.
        Event::listen(RegistrationPurged::class, RemoveSeatingOnRegistrationPurged::class);

        Event::listen(EventCreated::class, [ProjectEventWindow::class, 'handleCreated']);
        Event::listen(EventRescheduled::class, [ProjectEventWindow::class, 'handleRescheduled']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventWindow::class, 'handleDetailsUpdated']);

        // Whether the event may be named on a public page (D-RES-07), the
        // projection of Event's listing rule — ungated like the window.
        Event::listen(EventAnnounced::class, [ProjectEventWindow::class, 'handleAnnounced']);
        Event::listen(EventPublished::class, [ProjectEventWindow::class, 'handlePublished']);
        Event::listen(EventArchived::class, [ProjectEventWindow::class, 'handleArchived']);

        // A cancelled event is not reminded about (#614).
        Event::listen(EventCancelled::class, [ProjectEventWindow::class, 'handleCancelled']);

        // A concluded, archived or cancelled event is closed: no buyer or
        // holder changes a seat any more (D-RES-15, ADR-0092). Ungated like
        // the window: the fact must be there when the brand switches Resources on.
        Event::listen(EventConcluded::class, [ProjectEventWindow::class, 'handleConcluded']);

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
        Event::listen(RowSeatReminderSent::class, RecordRowReminderMetrics::class);
        Event::listen(RowClaimMoved::class, RecordRowMoveMetrics::class);

        // ADR-0090 point 6 (#613): a holder whose position the new row lacks
        // is told. Ungated: the move already happened.
        Event::listen(RowClaimMoved::class, NotifyHoldersOnRowClaimMoved::class);

        // #285: claims, seating tickets and operator-held places follow an
        // account merge, inside the merge transaction. Ungated.
        Event::listen(AccountsMerged::class, MoveResourcesDataOnAccountsMerged::class);
    }

    /**
     * Resources' first mail (#614, D-RES-13; ADR-0048 point 3: the claims, the
     * bindings and `resource_admissions` are this module's facts, Messaging
     * delivers). Two keys, both transactional — no topic, no opt-out, they say
     * where somebody's seat is or is not:
     *
     * - `resources.row-seat-reminder` — the morning seven days and one day
     *   before the event (`resources:remind-row-seats`), to a holder of a row
     *   ticket without a seat in the row and to the buyer while tickets have no
     *   holder; one mail for somebody who is both, so the two parts are
     *   optional paragraphs. Every `@if` directive sits on a line of its own
     *   (`.ai/rules/app-modules-src.md`: Blade leaves a directive glued to a
     *   word as literal text).
     * - `resources.row-seat-unpicked` — after a row moved, to each holder whose
     *   seat has no counterpart in the new row (D-RES-12); sent by #613's
     *   `MoveRowClaim`.
     *
     * Both locales ship (ADR-0068); English is the default and the fallback,
     * and the German bodies address the reader as *du*. The text names the
     * date, not "in a week", so it reads the same at both stages. Nothing here
     * promises a seat: nobody is assigned one and the entrance does not turn
     * anybody away (D-RES-13).
     */
    protected function registerMessageTemplates(): void
    {
        $registry = $this->app->make(TemplateRegistry::class);

        $registry->register(new MessageTemplate(
            key: 'resources.row-seat-reminder',
            subjects: [
                'de' => 'Bitte wähle deinen Sitzplatz: {{ $eventName }}',
                'en' => 'Please pick your seat: {{ $eventName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p><strong>{{ $eventName }}</strong> beginnt am <strong>{{ $eventStartsAt }}</strong>. Für deine Gruppe ist eine ganze Reihe reserviert: <strong>{{ $rowLabel }}</strong>.</p>
                    @if ($groupName)
                    <p>Gruppe: {{ $groupName }}</p>
                    @endif
                    @if ($seatsToPick === 1)
                    <p>Du hast in dieser Reihe noch keinen Platz gewählt. Such dir jetzt deinen Platz aus, damit ihr am Veranstaltungstag zusammensitzt.</p>
                    @elseif ($seatsToPick > 1)
                    <p>Du hast {{ $seatsToPick }} Tickets in dieser Reihe, für die noch kein Platz gewählt ist. Such die Plätze jetzt aus, damit ihr am Veranstaltungstag zusammensitzt.</p>
                    @endif
                    @if ($pickUrl)
                    <p><a href="{{ $pickUrl }}">Platz wählen</a></p>
                    @endif
                    @if ($notHandedOut === 1)
                    <p>Ein Ticket deiner Anmeldung ist noch nicht weitergegeben. Gib es an die Person weiter, die es nutzt – jede Person wählt danach ihren Platz in der Reihe selbst.</p>
                    @elseif ($notHandedOut > 1)
                    <p>{{ $notHandedOut }} Tickets deiner Anmeldung sind noch nicht weitergegeben. Gib sie an die Personen weiter, die sie nutzen – jede Person wählt danach ihren Platz in der Reihe selbst.</p>
                    @endif
                    @if ($ticketsUrl)
                    <p><a href="{{ $ticketsUrl }}">Tickets weitergeben</a></p>
                    @endif
                    <p>Es wird dir kein Platz automatisch zugewiesen, und dein Ticket gilt am Einlass auch ohne Platzwahl.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p><strong>{{ $eventName }}</strong> starts on <strong>{{ $eventStartsAt }}</strong>. A whole row is reserved for your group: <strong>{{ $rowLabel }}</strong>.</p>
                    @if ($groupName)
                    <p>Group: {{ $groupName }}</p>
                    @endif
                    @if ($seatsToPick === 1)
                    <p>You have not picked your seat in this row yet. Choose it now so that everybody sits together on the day.</p>
                    @elseif ($seatsToPick > 1)
                    <p>You hold {{ $seatsToPick }} tickets in this row and have not picked their seats yet. Choose them now so that everybody sits together on the day.</p>
                    @endif
                    @if ($pickUrl)
                    <p><a href="{{ $pickUrl }}">Choose your seat</a></p>
                    @endif
                    @if ($notHandedOut === 1)
                    <p>One ticket of your registration has not been handed on yet. Hand it to the person who will use it; each person then picks their own seat in the row.</p>
                    @elseif ($notHandedOut > 1)
                    <p>{{ $notHandedOut }} tickets of your registration have not been handed on yet. Hand them to the people who will use them; each person then picks their own seat in the row.</p>
                    @endif
                    @if ($ticketsUrl)
                    <p><a href="{{ $ticketsUrl }}">Hand on your tickets</a></p>
                    @endif
                    <p>No seat is assigned to you automatically, and your ticket is valid at the entrance with or without a seat choice.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'eventName' => 'SXLan 2027',
                'eventStartsAt' => '15.06.2027 10:00 CEST',
                'rowLabel' => 'Reihe 3',
                'groupName' => 'Die Kellerkinder',
                'seatsToPick' => 2,
                'notHandedOut' => 3,
                'pickUrl' => 'https://example.test/my/admissions/01J0000000000000000000000/seat',
                'ticketsUrl' => 'https://example.test/my/registrations/01J0000000000000000000001',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'resources.row-seat-unpicked',
            subjects: [
                'de' => 'Deine Reihe wurde verlegt – bitte wähle deinen Platz neu: {{ $eventName }}',
                'en' => 'Your row was moved – please pick your seat again: {{ $eventName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>Die Reihe deiner Gruppe für <strong>{{ $eventName }}</strong> ({{ $eventStartsAt }}) wurde von <strong>{{ $previousRowLabel }}</strong> nach <strong>{{ $rowLabel }}</strong> verlegt.</p>
                    <p>Dein bisheriger Platz hat in der neuen Reihe keine Entsprechung, deshalb ist dein Platz jetzt wieder offen. Such dir bitte einen neuen Platz in der Reihe aus.</p>
                    @if ($pickUrl)
                    <p><a href="{{ $pickUrl }}">Platz wählen</a></p>
                    @endif
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>Your group's row for <strong>{{ $eventName }}</strong> ({{ $eventStartsAt }}) was moved from <strong>{{ $previousRowLabel }}</strong> to <strong>{{ $rowLabel }}</strong>.</p>
                    <p>Your previous seat has no counterpart in the new row, so your seat is open again. Please choose a new seat in the row.</p>
                    @if ($pickUrl)
                    <p><a href="{{ $pickUrl }}">Choose your seat</a></p>
                    @endif
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'eventName' => 'SXLan 2027',
                'eventStartsAt' => '15.06.2027 10:00 CEST',
                'previousRowLabel' => 'Reihe 3',
                'rowLabel' => 'Reihe 5',
                'pickUrl' => 'https://example.test/my/admissions/01J0000000000000000000000/seat',
            ],
        ));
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
            $this->commands([ExpireResourceHoldsCommand::class, PlanImportCommand::class, PlanExportCommand::class, AssignPlaceCommand::class, ProbeSeatRace::class, ReplaySeatsCommand::class, ReplayStationsCommand::class, RemindRowSeatsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // `withoutOverlapping()` (Commerce's sweeps use the same guard):
            // the chunked read has no row lock, so a run that falls behind a
            // backlog — or a manual run colliding with the scheduled one —
            // must not stack a second pass on top of the first's, which
            // would let both select the same lapsed row and both emit
            // `ResourceBookingReleased` for it.
            $schedule->command(ExpireResourceHoldsCommand::class)->everyMinute()->withoutOverlapping(10);

            // The row-seat reminders (#614, D-RES-13): 09:00 in each event's own
            // zone is a wall-clock moment, so the sweep runs every quarter hour
            // and each claim, person and stage carries its own receipt. Offset
            // from the other 15-minute sweeps (E23: 3/18/33/48 carts, 8/23/38/53
            // registration orders, 11/26/41/56 pickups, 13/28/43/58 waitlist) and
            // from the five-minute jobs; `withoutOverlapping(15)` frees a mutex
            // a killed run left behind after one period.
            $schedule->command(RemindRowSeatsCommand::class)->cron('6,21,36,51 * * * *')->withoutOverlapping(15);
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

    /**
     * D-MCP-05 (ADR-0096): this module's `/v1` endpoints as MCP tools. Each line
     * is a decision about one endpoint — its name, and whether calling it is
     * destructive or idempotent (the hints a client shows its user).
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_resource_types', 'resources', 'api.v1.resource-types.index', 'List resource types'),
            new McpToolSpec('create_resource_type', 'resources', 'api.v1.resource-types.store', 'Create a resource type, or update the one with the same slug', null, true, true),
            new McpToolSpec('create_seating_plan', 'resources', 'api.v1.plans.store', 'Create a seating plan'),
            new McpToolSpec('get_seating_plan_document', 'resources', 'api.v1.plans.document', 'Show a seating plan document'),
            new McpToolSpec('publish_seating_plan', 'resources', 'api.v1.plans.publish', 'Publish a seating plan', null, true, false),
            new McpToolSpec('list_seating_plans', 'resources', 'api.v1.plans.index', 'List the seating plans of a brand'),
            new McpToolSpec('unpublish_seating_plan', 'resources', 'api.v1.plans.unpublish', 'Unpublish a seating plan', 'Hides its places from the picker; seats already booked stay.', true, true),
            new McpToolSpec('set_seating_plan_venue', 'resources', 'api.v1.plans.venue', 'Set or clear the venue of a seating plan', 'venueId is one of the event\'s venues, or null.', false, true),
            new McpToolSpec('save_seating_plan', 'resources', 'api.v1.plans.save', 'Replace the whole layout of a seating plan', 'expectedVersion is the plan\'s version from list_seating_plans; a stale one is refused. The whole document replaces the layout: read get_seating_plan_document first. An occupied place the save would remove needs a release resolution; a booked row cannot change.', true, false),
            new McpToolSpec('get_seating_plan_occupancy', 'resources', 'api.v1.plans.occupancy', 'Show who holds which place of a seating plan', null, false, null, true),
            new McpToolSpec('reserve_seat_place', 'resources', 'api.v1.plans.places.reserve', 'Reserve a place for the organisers', 'The place is taken out of sale like a sold seat.', false, false),
            new McpToolSpec('release_seat_place_reservation', 'resources', 'api.v1.plans.places.unreserve', 'Release an organiser\'s reservation of a place', null, true, false),
            new McpToolSpec('get_seat_stats', 'resources', 'api.v1.seating.stats', 'Show the seat figures of an event'),
            new McpToolSpec('list_unplaced_seat_claims', 'resources', 'api.v1.seating.unplaced', 'List the seat claims of an event that need a hand', null, false, null, true),
            new McpToolSpec('locate_seats', 'resources', 'api.v1.seating.locate', 'Find the places of some tickets or people at an event', 'admissions[] are ticket ids, users[] person ids, up to 40 each.', false, null, true),
            new McpToolSpec('list_seat_claim_place_options', 'resources', 'api.v1.seating.claims.place-options', 'List the places a seat claim may be placed on'),
            new McpToolSpec('list_seat_row_targets', 'resources', 'api.v1.seating.claims.row-targets', 'List the empty rows a row ticket may move to'),
            new McpToolSpec('list_seat_move_options', 'resources', 'api.v1.seating.bookings.move-options', 'List the places a booked seat may move to'),
            new McpToolSpec('place_seat_claim', 'resources', 'api.v1.seating.claims.place', 'Put a seat claim on places', 'Replaces what the claim holds: send every place it should hold afterwards, with its ticket id (admissionId) where it has one. Freeing a ticket\'s seat (releaseAdmissionIds) needs release-bookings. A row ticket is moved with move_row_ticket, not placed.', true, false),
            new McpToolSpec('set_row_ticket_group_name', 'resources', 'api.v1.seating.claims.group-name', 'Set or clear the group name of a row ticket', 'groupName null or empty clears it; the public plan shows it.', false, true),
            new McpToolSpec('move_row_ticket', 'resources', 'api.v1.seating.claims.move', 'Move a row ticket to an empty row', 'Moves the whole row. Holders whose seat does not survive are told by mail; unpickedAdmissionIds names them. Pick the row from list_seat_row_targets.', true, false),
            new McpToolSpec('swap_row_ticket_seats', 'resources', 'api.v1.seating.claims.swap', 'Swap the seats of two holders of a row ticket', null, true, false),
            new McpToolSpec('transfer_seat', 'resources', 'api.v1.seating.bookings.transfer', 'Move one booked seat to another place', 'Pick placeId from list_seat_move_options.', true, false),
            new McpToolSpec('release_seat', 'resources', 'api.v1.seating.bookings.release', 'Give one booked seat back', 'The place is free for others at once; a row ticket\'s unpicked seat belongs to the row and is refused.', true, false),
        );
    }
}
