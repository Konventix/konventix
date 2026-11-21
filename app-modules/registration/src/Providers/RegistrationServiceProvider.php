<?php

declare(strict_types=1);

namespace Konventix\Registration\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\AdmissionHolderAssigned;
use Konventix\Admission\Events\AdmissionHolderUnassigned;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Commerce\Events\CartLineExpired;
use Konventix\Commerce\Events\CartLineRemoved;
use Konventix\Commerce\Events\InvoiceIssued;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Events\OrderLineReversed;
use Konventix\Commerce\Events\OrderLineSettled;
use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderRefunded;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Events\PaymentReversed;
use Konventix\Commerce\Events\RegistrationLinePlacedInCart;
use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Retention\RetentionCategoryRegistry;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventAttendeeListPolicyChanged;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\VenueAssigned;
use Konventix\Event\Events\VenueUnassigned;
use Konventix\Event\Events\VenueUpdated;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Messaging\Contracts\RegisteredAudience;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Audience\EventAudience;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Pages\RegistrantAudience;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Reconciliation\DriftSource;
use Konventix\Platform\Sales\EventCapacity;
use Konventix\Platform\Sales\EventTicketTypes;
use Konventix\Platform\Sales\PublicTicketOffers;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Platform\Targets\TargetDirectory;
use Konventix\Platform\Users\AccountFootprints;
use Konventix\Registration\Attendees\PublicAttendees;
use Konventix\Registration\Audience\ConfirmedRegistrantsAudience;
use Konventix\Registration\Audience\RegistrationEventAudience;
use Konventix\Registration\Audience\RegistrationRegistrantAudience;
use Konventix\Registration\Blocks\TicketsForEventBlock;
use Konventix\Registration\Blocks\TicketStatsBlock;
use Konventix\Registration\Console\AnnounceRegistrationOwnershipCommand;
use Konventix\Registration\Console\AnnounceRegistrationStandingCommand;
use Konventix\Registration\Console\ExpireWaitlistOffersCommand;
use Konventix\Registration\Console\PurgeAbandonedRegistrationsCommand;
use Konventix\Registration\Data\EventAttendeesData;
use Konventix\Registration\Data\PublicOfferData;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Events\QuotaReleased;
use Konventix\Registration\Events\RegistrationApproved;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationEntryConditionAsserted;
use Konventix\Registration\Events\RegistrationEntryConditionDecided;
use Konventix\Registration\Events\RegistrationQuantityReduced;
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Registration\Events\RegistrationSubmitted;
use Konventix\Registration\Gdpr\RegistrationGdprHandler;
use Konventix\Registration\Imports\RegistrationImportSummary;
use Konventix\Registration\Listeners\AdjustQuotaOnPlaceSupplyChanged;
use Konventix\Registration\Listeners\CancelPendingRegistrationOnCartLineGone;
use Konventix\Registration\Listeners\CancelRegistrationOnOrderLineCancelled;
use Konventix\Registration\Listeners\CancelRegistrationOnOrderUndone;
use Konventix\Registration\Listeners\GrantCrewSeatOnCrewSeatGranted;
use Konventix\Registration\Listeners\MailOnRegistrationApproved;
use Konventix\Registration\Listeners\MailOnRegistrationCancelled;
use Konventix\Registration\Listeners\MailOnRegistrationConfirmed;
use Konventix\Registration\Listeners\MailOnRegistrationQuantityReduced;
use Konventix\Registration\Listeners\MailOnRegistrationRejected;
use Konventix\Registration\Listeners\MailOnRegistrationSubmitted;
use Konventix\Registration\Listeners\MarkInvoicedOnInvoiceIssued;
use Konventix\Registration\Listeners\Metrics\RecordEntryConditionMetrics;
use Konventix\Registration\Listeners\MoveRegistrationDataOnAccountsMerged;
use Konventix\Registration\Listeners\ProjectEventSummary;
use Konventix\Registration\Listeners\ProjectHeldTicket;
use Konventix\Registration\Listeners\ProjectRegistrant;
use Konventix\Registration\Listeners\PromoteOnQuotaReleased;
use Konventix\Registration\Listeners\PruneBillingFields;
use Konventix\Registration\Listeners\PruneEntryConditionAssertions;
use Konventix\Registration\Listeners\RecordCartHoldOnLinePlaced;
use Konventix\Registration\Listeners\RecordDeferredSettlementOnOrderLineSettlementDeferred;
use Konventix\Registration\Listeners\RecordDeferredSettlementOnOrderSettlementDeferred;
use Konventix\Registration\Listeners\RecordDoorVerification;
use Konventix\Registration\Listeners\RecordPaymentOnOrderLineSettled;
use Konventix\Registration\Listeners\RecordPaymentOnOrderPaid;
use Konventix\Registration\Listeners\RecordReversalOnOrderLineReversed;
use Konventix\Registration\Listeners\RecordReversalOnPaymentReversed;
use Konventix\Registration\Listeners\RevokeCrewSeatOnCrewSeatRevoked;
use Konventix\Registration\Metrics\RegistrationMetrics;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\InvalidateShopOffers;
use Konventix\Registration\Offers\PublicOffers;
use Konventix\Registration\Offers\RegistrationPublicTicketOffers;
use Konventix\Registration\Queries\ConfirmedTicketsQuery;
use Konventix\Registration\Queries\EntryConditionsQuery;
use Konventix\Registration\Queries\MyRegistrationsQuery;
use Konventix\Registration\Queries\PublicAttendeesQuery;
use Konventix\Registration\Queries\QuotasAdminQuery;
use Konventix\Registration\Queries\RegistrationsQuery;
use Konventix\Registration\Queries\RegistrationTypesAdminQuery;
use Konventix\Registration\Queries\TicketAvailabilityQuery;
use Konventix\Registration\Reconciliation\RegistrationDriftSource;
use Konventix\Registration\Search\EntryConditionSearchSource;
use Konventix\Registration\Search\QuotaSearchSource;
use Konventix\Registration\Search\RegistrationFootprintSource;
use Konventix\Registration\Search\RegistrationSearchSource;
use Konventix\Registration\Search\RegistrationTypeSearchSource;
use Konventix\Registration\Seating\RegistrationSeatUnitLedger;
use Konventix\Registration\Stats\RegistrationEventCapacity;
use Konventix\Registration\Stats\RegistrationEventTicketTypes;
use Konventix\Registration\Targets\RegistrationTargetProvider;
use Konventix\Resources\Events\PlaceSupplyChanged;
use Konventix\Staffing\Events\CrewSeatGranted;
use Konventix\Staffing\Events\CrewSeatRevoked;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class RegistrationServiceProvider extends ModuleServiceProvider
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
        return 'registration';
    }

    /**
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of(
                'registration.desk',
                'Registration Desk',
                Permission::ViewRegistrations,
                Permission::ApproveRegistrations,
                Permission::RejectRegistrations,
                Permission::CancelRegistrations,
                // D-REG-24: judging a declaration is desk work — the
                // `operator_checked` worklist is the registrations index.
                // Defining a condition (`ManageEntryConditions`) is not, for
                // the same reason the desk does not edit registration types.
                Permission::VerifyEntryConditions,
                Permission::ExportRegistrations,
            ),
        ];
    }

    /**
     * Platform's `Pages\RegistrantAudience` contract (Task 20), the same
     * inversion as Commerce's `WaitingRoomGate` binding: Platform owns the
     * interface and asks it who counts as a registrant of a brand; this
     * module answers from its own `registrations` table and never hands a
     * model across. Platform resolves it lazily and fails closed without it.
     */
    protected function registerBindings(): void
    {
        // #172: Registration's side of the read-model reconciliation.
        $this->app->tag([RegistrationDriftSource::class], DriftSource::TAG);

        $this->app->tag([RegistrationImportSummary::class], 'konventix.import-summary');

        $this->app->bind(RegistrantAudience::class, RegistrationRegistrantAudience::class);

        // Messaging's `Contracts\RegisteredAudience` (#102): an event's confirmed registrants.
        $this->app->bind(RegisteredAudience::class, ConfirmedRegistrantsAudience::class);

        // D-AUD-01: Platform's EventAudience asks every tagged contributor.
        $this->app->tag([RegistrationEventAudience::class], EventAudience::TAG);

        // Platform's `Seating\SeatUnitLedger` (#611, ADR-0090): a row claim
        // that changes size moves the registration's quota units here.
        $this->app->bind(SeatUnitLedger::class, RegistrationSeatUnitLedger::class);

        // Platform's `Sales\EventCapacity` (D-EVT-16, #623): the seats taken
        // of an event, from the `ticket-stats` block's event-wide figures,
        // for the `event-hero` block's capacity bar.
        $this->app->bind(EventCapacity::class, RegistrationEventCapacity::class);
        // Platform's `Sales\EventTicketTypes` (#759): every type of an event, sold or not, for Admission's badge rules.
        $this->app->bind(EventTicketTypes::class, RegistrationEventTicketTypes::class);

        // Platform's `Sales\PublicTicketOffers` (D-PUB-01, #757): the ticket
        // types of the public event page, for Event's LAN Party Publishing
        // document.
        $this->app->bind(PublicTicketOffers::class, RegistrationPublicTicketOffers::class);
    }

    /**
     * Registration learns payment outcomes from Commerce's events, never
     * from Commerce models (ADR-0006, SPEC.md "Consumes").
     */
    protected function registerListeners(): void
    {
        // The `shop.index` slot's cached offers (0.24.2 A2), in the `shop` scope.
        RegistrationType::observe(InvalidateShopOffers::class);
        EventSummary::observe(InvalidateShopOffers::class);
        // The registration form (0.24.2 A4), in the `event:{id}` scope.
        EntryCondition::observe(InvalidateShopOffers::class);

        Event::listen(OrderPaid::class, RecordPaymentOnOrderPaid::class);

        // ADR-0047 point 4 (Task 11): the counterpart for a cart order,
        // whose lines `OrderPaid` alone cannot tell apart.
        Event::listen(OrderLineSettled::class, RecordPaymentOnOrderLineSettled::class);

        // ADR-0071 point 3: the payer chose to settle later. The registration
        // holds its place unconfirmed and says so for Resources; the per-line
        // twin is a cart order's, exactly as with `OrderLineSettled`.
        Event::listen(OrderSettlementDeferred::class, RecordDeferredSettlementOnOrderSettlementDeferred::class);
        Event::listen(OrderLineSettlementDeferred::class, RecordDeferredSettlementOnOrderLineSettlementDeferred::class);

        // ADR-0057 point 5: a settled payment that left again revives the
        // receivable — `payment_status` back to pending — while the seat and
        // its quota stay held until the repayment deadline. The per-line twin
        // is a cart order's, exactly as with `OrderLineSettled`.
        Event::listen(PaymentReversed::class, RecordReversalOnPaymentReversed::class);
        Event::listen(OrderLineReversed::class, RecordReversalOnOrderLineReversed::class);

        // ADR-0057 point 5: the order no longer stands at all — the deadline
        // passed (`reversal_unpaid`) or the whole order was refunded — so the
        // contractual act ends too, releasing the quota to the waitlist.
        Event::listen(OrderCancelled::class, CancelRegistrationOnOrderUndone::class);
        Event::listen(OrderRefunded::class, CancelRegistrationOnOrderUndone::class);

        // The per-line twin, for a cart order the sweep cancelled: the
        // order-level event cannot say which of its lines to cancel, exactly
        // as `OrderPaid` cannot say which of them to confirm.
        Event::listen(OrderLineCancelled::class, CancelRegistrationOnOrderLineCancelled::class);

        // D-REG-12: a freed quota unit promotes the oldest queued waitlist
        // entry — including units released by expired offers, which is what
        // makes the queue drain itself.
        Event::listen(QuotaReleased::class, PromoteOnQuotaReleased::class);

        // Design §12b/#282: a place's bookability changed for a reason that
        // is not a sale (blocked, reserved, published…) — consume or
        // release the unit of whichever quota names that category.
        Event::listen(PlaceSupplyChanged::class, AdjustQuotaOnPlaceSupplyChanged::class);

        // ADR-0036: billing party freezes at first invoice.
        Event::listen(InvoiceIssued::class, MarkInvoicedOnInvoiceIssued::class);

        // #210: the sibling on creation — a settlement that went into the
        // cart instead of into an order, so the confirmation mail can name
        // the cart and its hold without reading Commerce's tables.
        Event::listen(RegistrationLinePlacedInCart::class, RecordCartHoldOnLinePlaced::class);

        // ADR-0047 point 3: a cart line that dies — expired or removed —
        // cancels the still-pending registration it was holding.
        Event::listen(CartLineExpired::class, CancelPendingRegistrationOnCartLineGone::class);
        Event::listen(CartLineRemoved::class, CancelPendingRegistrationOnCartLineGone::class);

        // Registrant read model for organizer lists (ADR-0004).
        Event::listen(UserRegistered::class, ProjectRegistrant::class);
        Event::listen(UserProfileUpdated::class, ProjectRegistrant::class);

        // Event read model, so a type is created against an event picked by
        // name rather than by pasted ULID (ADR-0004).
        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSummary::class, 'handleDetailsUpdated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);
        Event::listen(VenueAssigned::class, [ProjectEventSummary::class, 'handleVenueAssigned']);
        Event::listen(VenueUpdated::class, [ProjectEventSummary::class, 'handleVenueUpdated']);
        Event::listen(VenueUnassigned::class, [ProjectEventSummary::class, 'handleVenueUnassigned']);
        Event::listen(EventArchived::class, [ProjectEventSummary::class, 'handleArchived']);
        // ADR-0064 §6: the attendee-list switch, the only way this module
        // learns it — emitted at creation and on change, complete each time.
        Event::listen(EventAttendeeListPolicyChanged::class, [ProjectEventSummary::class, 'handleAttendeeListPolicyChanged']);
        // #240: `/shop` lists offers across every event, so the projection
        // has to know which events are public — `event.landing` gets that
        // from `Event::isVisibleOnLanding()`, which Registration may not
        // read. Both transitions out of `Draft`, and no listener for
        // `EventUnpublished`: unpublishing returns the event to `Announced`,
        // where the landing page still sells it (re-review N3).
        Event::listen(EventAnnounced::class, [ProjectEventSummary::class, 'handleAnnounced']);
        Event::listen(EventPublished::class, [ProjectEventSummary::class, 'handlePublished']);

        // ADR-0048 point 3: the module that owns an event owns its mail —
        // Registration's own lifecycle, told to the registrant every time
        // its state changes.
        Event::listen(RegistrationSubmitted::class, MailOnRegistrationSubmitted::class);
        Event::listen(RegistrationApproved::class, MailOnRegistrationApproved::class);
        Event::listen(RegistrationRejected::class, MailOnRegistrationRejected::class);
        Event::listen(RegistrationConfirmed::class, MailOnRegistrationConfirmed::class);
        Event::listen(RegistrationCancelled::class, MailOnRegistrationCancelled::class);

        // D-REG-15: the act got smaller rather than ending. Registered here
        // like the other five; Admission's and Commerce's listeners on the
        // same event live in their own providers and decide the ordering
        // between themselves (see `ReduceRegistrationQuantity`'s docblock).
        Event::listen(RegistrationQuantityReduced::class, MailOnRegistrationQuantityReduced::class);

        // ADR-0059 / spec §10: the two entry-condition counters. One
        // listener for both events, on this module's own events — never a
        // call into Platform from the Action that emitted them.
        Event::listen(RegistrationEntryConditionAsserted::class, [RecordEntryConditionMetrics::class, 'handle']);
        Event::listen(RegistrationEntryConditionDecided::class, [RecordEntryConditionMetrics::class, 'handle']);

        // D-REG-23 / spec §11: an entry-condition declaration ages on the
        // registration's own clock, started by `EventConcluded`. Compliance
        // publishes the rule and never touches this module's table; the
        // listener ignores every category but its own.
        Event::listen(RetentionPeriodElapsed::class, PruneEntryConditionAssertions::class);
        $this->app->make(RetentionCategoryRegistry::class)->register(PruneEntryConditionAssertions::CATEGORY, RetentionClockStart::EventConcluded);

        // #699: the billing details typed onto a registration or a waiting-list
        // entry age on the event's clock too. Off until an operator creates a
        // rule for the category; `compliance:retention-report` counts first.
        Event::listen(RetentionPeriodElapsed::class, PruneBillingFields::class);
        $this->app->make(RetentionCategoryRegistry::class)->register(PruneBillingFields::CATEGORY, RetentionClockStart::EventConcluded, PruneBillingFields::class, 12);

        // ADR-0066 §6.4, D-ADM-06: the door's answer, written back onto the
        // declaration it was checking. Admission's own event, which is the
        // only thing that crosses (ADR-0004) — it carries `{key, outcome}`
        // and this module is the one that knows what a key means. A refusal
        // records a fact and revokes nothing (T-8, ADR-0005).
        Event::listen(AdmissionCheckedIn::class, RecordDoorVerification::class);

        // #682, ADR-0064 amendment: "who is coming" counts and names ticket
        // holders, so the live tickets of a registration and their holders
        // are projected from Admission's events into `registration_held_tickets`.
        Event::listen(AdmissionIssued::class, [ProjectHeldTicket::class, 'handleIssued']);
        Event::listen(AdmissionHolderAssigned::class, [ProjectHeldTicket::class, 'handleHolderAssigned']);
        Event::listen(AdmissionHolderUnassigned::class, [ProjectHeldTicket::class, 'handleHolderUnassigned']);
        Event::listen(AdmissionRevoked::class, [ProjectHeldTicket::class, 'handleRevoked']);
        Event::listen(AdmissionOwnershipAnnounced::class, [ProjectHeldTicket::class, 'handleOwnershipAnnounced']);

        // #285: a merge moves the closed account's registrations, waitlist
        // entries and declarations to the survivor, inside the merge
        // transaction. Ungated: the event names no brand.
        Event::listen(AccountsMerged::class, MoveRegistrationDataOnAccountsMerged::class);

        // #803: Staffing's crew list gives a crew member a seat; the free,
        // system-managed registration that carries it is Registration's to
        // keep. Registration is a core module, so there is no gate to apply.
        Event::listen(CrewSeatGranted::class, GrantCrewSeatOnCrewSeatGranted::class);
        Event::listen(CrewSeatRevoked::class, RevokeCrewSeatOnCrewSeatRevoked::class);
    }

    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new RegistrationGdprHandler);
    }

    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            // The registrant's own, in the account menu. Its page reads
            // through `MyRegistrationsQuery` (`Capability::Authenticated`):
            // every signed-in person may run it, and the Query narrows to
            // their own rows — ownership is not a grantable capability.
            new NavigationItem(
                module: 'registration',
                label: 'My registrations',
                url: '/my/registrations',
                icon: 'ticket',
                order: 10,
                query: MyRegistrationsQuery::class,
                area: NavigationItem::AREA_ACCOUNT,
            ),
            new NavigationItem(
                module: 'registration',
                label: 'Registrations',
                url: '/admin/registrations',
                icon: 'clipboard-list',
                order: 20,
                query: RegistrationsQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'r',
            ),
            new NavigationItem(
                module: 'registration',
                label: 'Registration types',
                url: '/admin/registration-types',
                icon: 'ticket',
                order: 21,
                query: RegistrationTypesAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 't',
            ),
            // ADR-0066 §9.1 / D-REG-24: what a reduced fare rests on. Its
            // own capability, beside the offer it belongs to.
            new NavigationItem(
                module: 'registration',
                label: 'Entry conditions',
                url: '/admin/entry-conditions',
                // One of `resources/js/lib/navIcons.ts`'s known names — a
                // module names an icon, it does not import a component
                // (ADR-0003), and an unknown name silently falls back.
                icon: 'badge-percent',
                order: 22,
                query: EntryConditionsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            new NavigationItem(
                module: 'registration',
                label: 'Quotas',
                url: '/admin/quotas',
                icon: 'gauge',
                order: 23,
                query: QuotasAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );
    }

    /**
     * Registrations, ticket types, quotas and entry conditions in the console
     * search (#677, ADR-0099), each read through the Query of its own list.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new RegistrationSearchSource);
        $registry->add(new RegistrationTypeSearchSource);
        $registry->add(new QuotaSearchSource);
        $registry->add(new EntryConditionSearchSource);
    }

    /**
     * The account page's counted line for this module (#800).
     */
    protected function registerAccountFootprints(AccountFootprints $registry): void
    {
        $registry->add(new RegistrationFootprintSource);
    }

    /**
     * The waitlist-offer mail (D-REG-12) plus the five lifecycle mails
     * (ADR-0048 point 3); sending is Messaging's concern, this module only
     * declares what its mail says.
     */
    protected function registerMessageTemplates(): void
    {
        $registry = $this->app->make(TemplateRegistry::class);

        $registry->register(new MessageTemplate(
            key: 'registration.waitlist-offer',
            subjects: [
                'de' => 'Ein Platz ist frei geworden',
                'en' => 'A spot has opened up',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Gute Nachrichten: Auf der Warteliste ist ein Platz für dich frei geworden.</p>
                    <p><a href="{{ $claimUrl }}">Platz jetzt verbindlich annehmen</a></p>
                    <p>Das Angebot gilt bis {{ $offerExpiresAt }} — danach rückt die nächste Person nach.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Good news: a waitlist spot has opened up for you.</p>
                    <p><a href="{{ $claimUrl }}">Claim your spot now</a></p>
                    <p>The offer is valid until {{ $offerExpiresAt }} — after that it passes to the next person in line.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'claimUrl' => 'https://example.test/waitlist/claim/abc123',
                'offerExpiresAt' => '28.08.2026 18:00',
            ],
        ));

        // ADR-0048 point 3: Registration's own lifecycle mail — one key per
        // event, `Data\RegistrationMailData` the shared payload. `nextStep`
        // and `cancelReason` branch with whitespace-safe `@if`/`@elseif`
        // (`.ai/rules/app-modules-src.md`) — every directive on its own
        // line — since the wording each names is inherently locale-specific
        // and cannot be precomputed in PHP.
        $registry->register(new MessageTemplate(
            key: 'registration.submitted',
            subjects: [
                'de' => 'Deine Anmeldung ist eingegangen',
                'en' => 'Your registration has been received',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hallo {{ $holderName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    @if ($eventName)
                    <p>Deine Anmeldung zu {{ $eventName }} ({{ $registrationTypeName }}) ist bei uns eingegangen.</p>
                    @else
                    <p>Deine Anmeldung ({{ $registrationTypeName }}) ist bei uns eingegangen.</p>
                    @endif
                    @if ($nextStep === 'approval')
                    <p>Wir prüfen deine Anmeldung und melden uns.</p>
                    @elseif ($nextStep === 'pay')
                    <p>Bitte schließ die Zahlung ab — der Link ist auf deiner <a href="{{ $registrationUrl }}">Anmeldeseite</a>.</p>
                    @elseif ($nextStep === 'invoice')
                    <p>Du bekommst eine Rechnung per E-Mail.</p>
                    @else
                    <p>Deine Anmeldung ist bestätigt.</p>
                    @endif
                    <p><a href="{{ $registrationUrl }}">Zu deiner Anmeldung</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hello {{ $holderName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    @if ($eventName)
                    <p>Your registration for {{ $eventName }} ({{ $registrationTypeName }}) has been received.</p>
                    @else
                    <p>Your registration ({{ $registrationTypeName }}) has been received.</p>
                    @endif
                    @if ($nextStep === 'approval')
                    <p>We are reviewing your registration and will get back to you.</p>
                    @elseif ($nextStep === 'pay')
                    <p>Please complete the payment — the link is on your <a href="{{ $registrationUrl }}">registration page</a>.</p>
                    @elseif ($nextStep === 'invoice')
                    <p>You will receive an invoice by email.</p>
                    @else
                    <p>Your registration is confirmed.</p>
                    @endif
                    <p><a href="{{ $registrationUrl }}">Go to your registration</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'holderName' => 'Erika Musterfrau',
                'eventName' => 'SXLan 2026',
                'registrationTypeName' => 'Teilnehmer-Ticket',
                'nextStep' => 'pay',
                'registrationUrl' => 'https://example.test/my/registrations/abc123',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'registration.approved',
            subjects: [
                'de' => 'Deine Anmeldung wurde angenommen',
                'en' => 'Your registration has been accepted',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hallo {{ $holderName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    @if ($eventName)
                    <p>Deine Anmeldung zu {{ $eventName }} ({{ $registrationTypeName }}) wurde angenommen.</p>
                    @else
                    <p>Deine Anmeldung ({{ $registrationTypeName }}) wurde angenommen.</p>
                    @endif
                    @if ($nextStep === 'approval')
                    <p>Wir prüfen deine Anmeldung und melden uns.</p>
                    @elseif ($nextStep === 'pay')
                    <p>Bitte schließ die Zahlung ab — der Link ist auf deiner <a href="{{ $registrationUrl }}">Anmeldeseite</a>.</p>
                    @elseif ($nextStep === 'invoice')
                    <p>Du bekommst eine Rechnung per E-Mail.</p>
                    @else
                    <p>Deine Anmeldung ist bestätigt.</p>
                    @endif
                    <p><a href="{{ $registrationUrl }}">Zu deiner Anmeldung</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hello {{ $holderName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    @if ($eventName)
                    <p>Your registration for {{ $eventName }} ({{ $registrationTypeName }}) has been accepted.</p>
                    @else
                    <p>Your registration ({{ $registrationTypeName }}) has been accepted.</p>
                    @endif
                    @if ($nextStep === 'approval')
                    <p>We are reviewing your registration and will get back to you.</p>
                    @elseif ($nextStep === 'pay')
                    <p>Please complete the payment — the link is on your <a href="{{ $registrationUrl }}">registration page</a>.</p>
                    @elseif ($nextStep === 'invoice')
                    <p>You will receive an invoice by email.</p>
                    @else
                    <p>Your registration is confirmed.</p>
                    @endif
                    <p><a href="{{ $registrationUrl }}">Go to your registration</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'holderName' => 'Erika Musterfrau',
                'eventName' => 'SXLan 2026',
                'registrationTypeName' => 'Teilnehmer-Ticket',
                'nextStep' => 'pay',
                'registrationUrl' => 'https://example.test/my/registrations/abc123',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'registration.rejected',
            subjects: [
                'de' => 'Deine Anmeldung wurde abgelehnt',
                'en' => 'Your registration has been declined',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hallo {{ $holderName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    @if ($eventName)
                    <p>Deine Anmeldung zu {{ $eventName }} ({{ $registrationTypeName }}) wurde leider abgelehnt.</p>
                    @else
                    <p>Deine Anmeldung ({{ $registrationTypeName }}) wurde leider abgelehnt.</p>
                    @endif
                    @if ($reason === 'capacity')
                    <p>Grund: Die Kapazität war ausgeschöpft.</p>
                    @elseif ($reason === 'incomplete')
                    <p>Grund: Deine Angaben waren unvollständig.</p>
                    @elseif ($reason === 'duplicate')
                    <p>Grund: Es liegt bereits eine Anmeldung von dir vor.</p>
                    @else
                    <p>Grund: {{ $reason }}</p>
                    @endif
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hello {{ $holderName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    @if ($eventName)
                    <p>Your registration for {{ $eventName }} ({{ $registrationTypeName }}) has unfortunately been declined.</p>
                    @else
                    <p>Your registration ({{ $registrationTypeName }}) has unfortunately been declined.</p>
                    @endif
                    @if ($reason === 'capacity')
                    <p>Reason: Capacity was exhausted.</p>
                    @elseif ($reason === 'incomplete')
                    <p>Reason: Your details were incomplete.</p>
                    @elseif ($reason === 'duplicate')
                    <p>Reason: A registration from you already exists.</p>
                    @else
                    <p>Reason: {{ $reason }}</p>
                    @endif
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'holderName' => 'Erika Musterfrau',
                'eventName' => 'SXLan 2026',
                'registrationTypeName' => 'Teilnehmer-Ticket',
                'reason' => 'capacity',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'registration.confirmed',
            subjects: [
                'de' => 'Bestätigt: {{ $registrationTypeName }}',
                'en' => 'Confirmed: {{ $registrationTypeName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hallo {{ $holderName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    @if ($eventName)
                    <p>Deine Anmeldung zu {{ $eventName }} ({{ $registrationTypeName }}) ist bestätigt.</p>
                    @else
                    <p>Deine Anmeldung ({{ $registrationTypeName }}) ist bestätigt.</p>
                    @endif
                    @isset($cartUrl)
                    <p>Die Zahlung läuft über deinen <a href="{{ $cartUrl }}">Warenkorb</a>. Dein Platz ist dort bis {{ $cartHoldExpiresAt }} reserviert — danach wird die Reservierung freigegeben.</p>
                    @endisset
                    <p>Alles Weitere (Einlass, Unterlagen) findest du auf deiner <a href="{{ $registrationUrl }}">Anmeldeseite</a>.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hello {{ $holderName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    @if ($eventName)
                    <p>Your registration for {{ $eventName }} ({{ $registrationTypeName }}) is confirmed.</p>
                    @else
                    <p>Your registration ({{ $registrationTypeName }}) is confirmed.</p>
                    @endif
                    @isset($cartUrl)
                    <p>Payment goes through your <a href="{{ $cartUrl }}">cart</a>. Your place is reserved there until {{ $cartHoldExpiresAt }} — after that the reservation is released.</p>
                    @endisset
                    <p>Everything else (admission, documents) is on your <a href="{{ $registrationUrl }}">registration page</a>.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'holderName' => 'Erika Musterfrau',
                'eventName' => 'SXLan 2026',
                'registrationTypeName' => 'Teilnehmer-Ticket',
                'registrationUrl' => 'https://example.test/my/registrations/abc123',
                'cartUrl' => 'https://example.test/cart',
                'cartHoldExpiresAt' => '08.09.2026 00:30 UTC',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'registration.cancelled',
            subjects: [
                'de' => 'Deine Anmeldung wurde storniert',
                'en' => 'Your registration has been cancelled',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hallo {{ $holderName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    @if ($eventName)
                    <p>Deine Anmeldung zu {{ $eventName }} ({{ $registrationTypeName }}) wurde storniert.</p>
                    @else
                    <p>Deine Anmeldung ({{ $registrationTypeName }}) wurde storniert.</p>
                    @endif
                    @if ($cancelReason === 'cart_expired')
                    <p>Deine Reservierung ist abgelaufen, bevor die Zahlung einging.</p>
                    @elseif ($cancelReason === 'cart_line_removed')
                    <p>Du hast diese Anmeldung aus deinem Warenkorb entfernt.</p>
                    @elseif ($cancelReason === 'registrant')
                    <p>Die Stornierung erfolgte auf deinen Wunsch.</p>
                    @else
                    <p>Die Stornierung erfolgte durch den Veranstalter.</p>
                    @endif
                    @if ($wasPaid)
                    <p>Eine bereits geleistete Zahlung wird erstattet; du bekommst dazu eine Gutschrift.</p>
                    @endif
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hello {{ $holderName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    @if ($eventName)
                    <p>Your registration for {{ $eventName }} ({{ $registrationTypeName }}) has been cancelled.</p>
                    @else
                    <p>Your registration ({{ $registrationTypeName }}) has been cancelled.</p>
                    @endif
                    @if ($cancelReason === 'cart_expired')
                    <p>Your reservation expired before payment was received.</p>
                    @elseif ($cancelReason === 'cart_line_removed')
                    <p>You removed this registration from your cart.</p>
                    @elseif ($cancelReason === 'registrant')
                    <p>The cancellation was made at your request.</p>
                    @else
                    <p>The cancellation was made by the organizer.</p>
                    @endif
                    @if ($wasPaid)
                    <p>Any payment already made will be refunded; you will receive a credit note for it.</p>
                    @endif
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'holderName' => 'Erika Musterfrau',
                'eventName' => 'SXLan 2026',
                'registrationTypeName' => 'Teilnehmer-Ticket',
                'cancelReason' => 'registrant',
                'wasPaid' => true,
            ],
        ));

        // D-REG-15: the sixth lifecycle mail. The act did not end — it got
        // smaller — so the body says what is left rather than what was
        // taken, and names the refund without promising a date: the money
        // goes back through Commerce's own queued refund.
        $registry->register(new MessageTemplate(
            key: 'registration.quantity-reduced',
            subjects: [
                'de' => 'Deine Anmeldung wurde reduziert',
                'en' => 'Your registration has been reduced',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hallo {{ $holderName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    @if ($eventName)
                    <p>Deine Anmeldung zu {{ $eventName }} ({{ $registrationTypeName }}) wurde um {{ $removedUnits }} Einheit(en) reduziert.</p>
                    @else
                    <p>Deine Anmeldung ({{ $registrationTypeName }}) wurde um {{ $removedUnits }} Einheit(en) reduziert.</p>
                    @endif
                    <p>Es bleiben {{ $newQuantity }} Einheit(en) gebucht.</p>
                    @if ($wasPaid)
                    <p>Der Betrag für die entfallenen Einheiten wird erstattet; du bekommst dazu eine Gutschrift.</p>
                    @endif
                    <p>Den aktuellen Stand siehst du auf deiner <a href="{{ $registrationUrl }}">Anmeldeseite</a>.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hello {{ $holderName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    @if ($eventName)
                    <p>Your registration for {{ $eventName }} ({{ $registrationTypeName }}) has been reduced by {{ $removedUnits }} unit(s).</p>
                    @else
                    <p>Your registration ({{ $registrationTypeName }}) has been reduced by {{ $removedUnits }} unit(s).</p>
                    @endif
                    <p>{{ $newQuantity }} unit(s) remain booked.</p>
                    @if ($wasPaid)
                    <p>The amount for the removed units will be refunded; you will receive a credit note for it.</p>
                    @endif
                    <p>The current state is on your <a href="{{ $registrationUrl }}">registration page</a>.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'holderName' => 'Erika Musterfrau',
                'eventName' => 'SXLan 2026',
                'registrationTypeName' => 'Teilnehmer-Ticket',
                'registrationUrl' => 'https://example.test/my/registrations/abc123',
                'removedUnits' => 2,
                'newQuantity' => 1,
                'wasPaid' => true,
            ],
        ));
    }

    /**
     * Offer expiry runs on the scheduler; expiry releases the held units,
     * which re-triggers promotion (see ExpireWaitlistOffers).
     */
    public function boot(): void
    {
        parent::boot();

        $this->registerMetrics();

        // #693 (review S3): the registration POST. Keyed by account, never by
        // address: a LAN venue shares one public address and a rush at sales
        // start must not throttle the hall. Thirty a minute is far above a
        // person correcting a form again and again, and still bounds a script.
        RateLimiter::for('registration-submit', static fn (Request $request): Limit => Limit::perMinute(30)
            ->by('registration-submit:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        $this->commands([ExpireWaitlistOffersCommand::class, AnnounceRegistrationOwnershipCommand::class, AnnounceRegistrationStandingCommand::class, PurgeAbandonedRegistrationsCommand::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // `withoutOverlapping()` (#8), the guard Commerce's
            // `commerce:expire-carts` has carried since Task 11 and for the
            // same reason: a rush that makes one sweep run past the next
            // fifteen-minute tick must not stack a second run on top of it.
            // Two sweeps over the same offers is not a slow sweep twice —
            // `ExpireWaitlistOffers` reads its rows outside the per-entry
            // transaction, so both runs see the same lapsed entry, and the
            // loser blocks on the quota lock only to release the same unit a
            // second time once the winner commits. Capacity is then invented
            // out of nothing and the queue over-promises it.
            // Offset from the other sweeps and from the minute and five-minute jobs (E23).
            $schedule->command('registration:expire-waitlist-offers')->cron('13,28,43,58 * * * *')->withoutOverlapping(15);

            // D-CHK-06: abandoned checkouts are kept thirty days, then go.
            // Off the quarter-hour sweeps and the minute jobs.
            $schedule->command('registration:purge-abandoned')->dailyAt('03:40')->withoutOverlapping(60);
        });
    }

    /**
     * Registration's metrics (ADR-0059, ADR-0066 spec §10): catalogue
     * entries here, the recorder in `Listeners\Metrics`. No gauge — both
     * entries are counters on this module's own events, and the host never
     * learns these names.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...RegistrationMetrics::definitions());
    }

    /**
     * Registration's static-page blocks: `tickets-for-event` (bugfix round
     * 2026-09-21, Task 7), one event's public offers on any composed page,
     * and `ticket-stats` (D-REG-25, D-REG-26), how many of its tickets are
     * sold. Same hook Platform's own `text`/`hero`/`cards` blocks and Event's
     * `event-hero` use, so Platform never learns Registration exists
     * (ADR-0003).
     */
    protected function registerBlockTypes(): void
    {
        $this->app->make(BlockRegistry::class)->register(new TicketsForEventBlock);
        $this->app->make(BlockRegistry::class)->register(new TicketStatsBlock);
    }

    /**
     * Two contributions to Event's UI slots (ADR-0003 enforcement point 3,
     * docs/decisions/0003). Event never queries this module's models in
     * either case — it hands over a slot and a context, and what comes back
     * is Registration's business.
     *
     * They differ in how they get their data, because their pages differ.
     * The admin card fetches its own numbers client-side, so an organizer
     * can refresh them without reloading. The landing page's offers are
     * resolved server-side through the closure prop-bag: it is the call to
     * action on a public page, and a call to action that appears one network
     * round trip after the page is not one.
     *
     * The closure is `static` deliberately — `SlotRegistry` is a singleton
     * that outlives the request under Octane, and a closure capturing `$this`
     * would pin this provider in memory with it.
     */
    protected function registerSlots(): void
    {
        $slots = $this->app->make(SlotRegistry::class);

        $slots->add(
            slot: 'event.admin.dashboard',
            module: 'registration',
            component: 'registration/EventStatsCard',
            props: [],
            order: 10,
        );

        $slots->add(
            slot: 'event.landing',
            module: 'registration',
            component: 'registration/EventOffers',
            // The rule itself — `Public` types only (D-COM-02), sale not
            // over (#218), by name — lives in `PublicOffers`, shared with
            // the `tickets-for-event` block so the two cannot drift.
            // Cached per event (60 s, ending at the next sales boundary);
            // nothing in it depends on the viewer.
            props: static fn (array $context): array => [
                'offers' => PublicOffers::cachedForEvent((string) app(BrandContext::class)->id(), (string) $context['eventId']),
            ],
            order: 10,
        );

        // Who is coming (ADR-0064), after the offers. The switch lives on
        // this module's `EventSummary` projection, not on Event's row; when
        // it is `off` the card gets `null` and renders nothing, and the
        // count and names are never computed. `auth()` is read here, at
        // request time, for the `members` half of the switch.
        $slots->add(
            slot: 'event.landing',
            module: 'registration',
            component: 'registration/EventAttendees',
            props: static function (array $context): array {
                // The page's own public read (ADR-0015 step 2 R1): an `off`
                // list is absent, so the card gets `null` as before.
                $summary = app(ActionDispatcher::class)->as(Actor::system('registration:public'))
                    ->query(PublicAttendeesQuery::class)
                    ->where('event_id', $context['eventId'])
                    ->first();

                if ($summary === null) {
                    return ['listing' => null];
                }

                return [
                    'listing' => EventAttendeesData::ofSummary(
                        $summary,
                        viewerSignedIn: auth()->check(),
                        count: PublicAttendees::cachedCount($summary->brand_id, $summary->event_id),
                    )->toArray(),
                ];
            },
            order: 15,
        );

        // The shop's brand-wide counterpart (GitLab #240). `/shop` lists
        // what a brand sells with no event in the address, and until this
        // it listed goods only — a visitor who landed there saw the
        // merchandise and no way to register for anything, though ADR-0047
        // point 3 has a registration join the same cart.
        //
        // The same window rule as the landing slot, deliberately: one
        // module, one answer to "may this be bought now". The event's name
        // travels with each offer because "Weekend Ticket" on its own does
        // not say what it is a ticket to, and it comes from this module's
        // own `EventSummary` projection (ADR-0004).
        //
        // Unlike `event.landing`, this one needs its own visibility gate:
        // that slot cannot run for a hidden event at all, because
        // `EventLandingController` 404s on `Event::isVisibleOnLanding()`
        // long before it. `/shop` is addressed by no event, so it carries
        // the whole rule itself — and the rule a *listing* owes is the
        // stricter `Event::scopeListedPublicly()`: out of `Draft`
        // (`public_since`), `Public` rather than `Unlisted` (`visibility`),
        // and not archived. Each of the three was a real leak: next year's
        // unannounced convention, an invite-only track, last year's
        // edition.
        $slots->add(
            slot: 'shop.index',
            module: 'registration',
            component: 'registration/ShopOffers',
            props: static function (array $context): array {
                $brandId = app(BrandContext::class)->id();

                if ($brandId === null) {
                    return ['offers' => []];
                }

                // Cached in the brand's `shop` scope (0.24.2 A2), bumped by
                // `InvalidateShopOffers`; the TTL ends at the next sales
                // boundary so "announced" and "on sale" flip on time.
                /** @var array{offers: list<array<string, mixed>>, ttl: int} $entry */
                $entry = app(BrandCache::class)->rememberIn(
                    $brandId,
                    'shop',
                    'registration-offers:'.app()->getLocale(),
                    static function (): array {
                        // One bounded read of the projection, and the *positive*
                        // form of the filter (review finding 2): a subquery over
                        // the summaries that are public and unarchived, rather than
                        // a full-table read inlined as a growing literal
                        // `NOT IN (…)`. It is also the only shape that can express
                        // finding 1 — an event this module cannot name, or cannot
                        // confirm is public, is exactly the one `/shop` must not
                        // advertise.
                        //
                        // Blocker 2: a listing surface owes
                        // `Event::scopeListedPublicly()`, not `isVisibleOnLanding()`
                        // — an `Unlisted` event is reachable by its own link and
                        // never enumerated. The rule is `EventSummary::scopeListedPublicly()`,
                        // shared with the `tickets-for-event` block.
                        $listable = EventSummary::query()->listedPublicly();

                        // Name and slug together (Task 17c): the card links the
                        // event's name to its page.
                        $summaries = (clone $listable)->get(['event_id', 'name', 'slug'])->keyBy('event_id');

                        /** @var list<RegistrationType> $types */
                        $types = array_values(PublicOffers::query()
                            ->whereIn('event_id', (clone $listable)->select('event_id'))
                            ->get()
                            ->all());

                        // What the offers actually cost (#234, D-COM-20). `/shop`
                        // used to get its end prices from `ShopController`, which
                        // filled `unitAmountGross` into this payload on the way out
                        // — the reason it was the only public surface with one.
                        // They are computed here now, through Platform's contract,
                        // once for the whole list; the landing page and the
                        // `tickets-for-event` block get theirs the same way, from
                        // `PublicOffers::forEvent()`.
                        $endPrices = PublicOffers::endPricesWithDoorFeeFor($types);

                        return [
                            // The door phase's start is a boundary too (#823).
                            'ttl' => PublicOffers::ttlFor($types),
                            'offers' => array_map(
                                fn (RegistrationType $type, int $index): array => PublicOfferData::ofType(
                                    $type,
                                    // Never null here: the subquery above already
                                    // dropped every type whose event has no listable
                                    // summary (review finding 3).
                                    (string) $summaries->get($type->event_id)?->name,
                                    $summaries->get($type->event_id)?->slug,
                                    $endPrices['current'][$index],
                                    $endPrices['doorFee'][$index],
                                )->toArray(),
                                $types,
                                array_keys($types),
                            ),
                        ];
                    },
                    static fn (array $entry): int => $entry['ttl'],
                );

                return ['offers' => $entry['offers']];
            },
            order: 10,
        );
    }

    /**
     * Registration's console-dashboard cards (#514, step-2 addendum §4): the
     * next event's ticket types against capacity (live), confirmed tickets
     * per bucket and the sales curve against the previous event (cached).
     * Each card reads through its own Query, so the page offers it only to
     * whoever may run that Query.
     */
    protected function registerDashboardCards(DashboardCards $cards): void
    {
        $cards->add(new DashboardCard(
            key: 'registration.tickets',
            module: 'registration',
            zone: DashboardCard::ZONE_NEXT_EVENT,
            component: 'registration/dashboard/TicketsCard',
            endpoint: 'admin.dashboard.registration.tickets',
            query: TicketAvailabilityQuery::class,
            order: 20,
        ));

        $cards->add(new DashboardCard(
            key: 'registration.confirmed',
            module: 'registration',
            zone: DashboardCard::ZONE_TRENDS,
            component: 'registration/dashboard/ConfirmedTicketsCard',
            endpoint: 'admin.dashboard.registration.confirmed',
            query: ConfirmedTicketsQuery::class,
            order: 20,
        ));

        $cards->add(new DashboardCard(
            key: 'registration.sales-curve',
            module: 'registration',
            zone: DashboardCard::ZONE_TRENDS,
            component: 'registration/dashboard/SalesCurveCard',
            endpoint: 'admin.dashboard.registration.sales-curve',
            query: ConfirmedTicketsQuery::class,
            order: 25,
        ));
    }

    /**
     * The `registration_type` and `entry_condition` kinds of Platform's
     * target registry (ADR-0066 §7.3, D-CPL-11) — a boot-time contribution
     * in `registerSlots()`'s shape. This module owns the rows; whoever needs
     * one named for a picker asks Platform, never this module (ADR-0004).
     */
    protected function registerTargetProviders(): void
    {
        $this->app->make(TargetDirectory::class)->register(new RegistrationTargetProvider);
    }

    /**
     * D-MCP-05 (ADR-0096): this module's `/v1` endpoints as MCP tools. Each line
     * is a decision about one endpoint — its name, and whether calling it is
     * destructive or idempotent (the hints a client shows its user).
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_registration_types', 'registration', 'api.v1.registration-types.index', 'List registration types'),
            new McpToolSpec('update_registration_type', 'registration', 'api.v1.registration-types.update', 'Update a registration type', null, true, true),
            new McpToolSpec('delete_registration_type', 'registration', 'api.v1.registration-types.destroy', 'Delete a registration type', null, true, true),
            new McpToolSpec('import_registration_types', 'registration', 'api.v1.imports.registration-types', 'Import registration types', null, true, true),
            new McpToolSpec('list_imported_registrations', 'registration', 'api.v1.imports.registrations.index', 'List imported registrations', personalData: true),
            new McpToolSpec('import_registrations', 'registration', 'api.v1.imports.registrations.store', 'Import registrations', null, true, true),
            new McpToolSpec('list_quotas', 'registration', 'api.v1.quotas.index', 'List quotas'),
            new McpToolSpec('create_quota', 'registration', 'api.v1.quotas.store', 'Create a quota'),
            new McpToolSpec('link_quota_registration_types', 'registration', 'api.v1.quotas.link', 'Set the registration types of a quota', null, true, true),
            new McpToolSpec('update_quota', 'registration', 'api.v1.quotas.update', 'Update a quota', null, true, true),
            new McpToolSpec('get_registration_stats', 'registration', 'api.v1.events.registration-stats', 'Get the registration figures of an event'),
            new McpToolSpec('list_registrations', 'registration', 'api.v1.registrations.index', 'List registrations', personalData: true),
            new McpToolSpec('get_registration', 'registration', 'api.v1.registrations.show', 'Get a registration with its entry-condition declarations', personalData: true),
            new McpToolSpec('approve_registrations', 'registration', 'api.v1.registrations.approve', 'Approve submitted registrations', 'Mails the buyers; cannot be undone.', true, false),
            new McpToolSpec('decide_entry_condition', 'registration', 'api.v1.registrations.entry-conditions.decide', 'Verify, refuse or waive an entry-condition declaration', null, true, true),
            new McpToolSpec('list_entry_conditions', 'registration', 'api.v1.entry-conditions.index', 'List entry conditions'),
            new McpToolSpec('create_entry_condition', 'registration', 'api.v1.entry-conditions.store', 'Create an entry condition'),
            new McpToolSpec('update_entry_condition', 'registration', 'api.v1.entry-conditions.update', 'Update an entry condition', null, true, true),
            new McpToolSpec('archive_entry_condition', 'registration', 'api.v1.entry-conditions.archive', 'Archive an entry condition', null, true, true),
        );

        $tools->exempt('api.v1.registration-types.store', 'The type form is the largest input in the API and alone breaks the tool size budget (#688, #738); a client creates types through the REST endpoint, or with import_registration_types.');
    }
}
