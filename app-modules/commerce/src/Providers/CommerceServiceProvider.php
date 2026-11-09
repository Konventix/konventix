<?php

declare(strict_types=1);

namespace Konventix\Commerce\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Commerce\Actions\UpdateCommerceBrandSettings;
use Konventix\Commerce\Cart\BrandShopCatalogue;
use Konventix\Commerce\Cart\CartSummary;
use Konventix\Commerce\Cart\InvalidateShopCatalogue;
use Konventix\Commerce\Cart\InvalidateShopVisibility;
use Konventix\Commerce\Console\BackfillOrderEvents;
use Konventix\Commerce\Console\BrandsWithoutPayment;
use Konventix\Commerce\Console\CancelUnpaidReversals;
use Konventix\Commerce\Console\ExpireCartsCommand;
use Konventix\Commerce\Console\ExpireRegistrationOrdersCommand;
use Konventix\Commerce\Console\ProbeInvoiceNumbering;
use Konventix\Commerce\Console\PurgeAbandonedCheckoutsCommand;
use Konventix\Commerce\Console\ReclassifyAbandonedOrdersCommand;
use Konventix\Commerce\Console\ReconcilePayments;
use Konventix\Commerce\Console\RefundAttemptsCommand;
use Konventix\Commerce\Console\RemindPickupOrdersCommand;
use Konventix\Commerce\Console\ReportInvoiceRetention;
use Konventix\Commerce\Console\RunDunningSweep;
use Konventix\Commerce\Console\VerifyInvoiceDocuments;
use Konventix\Commerce\Console\WaitingRoomTick;
use Konventix\Commerce\Coupons\CommerceCouponQuote;
use Konventix\Commerce\Coupons\RegistrationCouponOffer;
use Konventix\Commerce\Dashboard\OverdueSettlementAttention;
use Konventix\Commerce\Dashboard\PendingSettlementAttention;
use Konventix\Commerce\Data\CommerceBrandSettingsData;
use Konventix\Commerce\Data\RegistrationCartSettlementData;
use Konventix\Commerce\Data\RegistrationSettlementData;
use Konventix\Commerce\Data\ShopProductData;
use Konventix\Commerce\Data\WaitingRoomSettingsData;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OperationsNoticeKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CartExpired;
use Konventix\Commerce\Events\CouponRedeemed;
use Konventix\Commerce\Events\CouponRedemptionReleased;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineHandedOver;
use Konventix\Commerce\Events\OrderLinePrepared;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Events\OrderRefunded;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Events\PaymentAttemptAbandoned;
use Konventix\Commerce\Events\PaymentFailed;
use Konventix\Commerce\Events\PaymentReceived;
use Konventix\Commerce\Events\PaymentReversalRecorded;
use Konventix\Commerce\Events\PaymentReversed;
use Konventix\Commerce\Events\PaymentUnapplied;
use Konventix\Commerce\Events\PickupReminderSent;
use Konventix\Commerce\Events\StockExhausted;
use Konventix\Commerce\Fulfillment\CommercePickupHandover;
use Konventix\Commerce\Fulfillment\PickupPoints;
use Konventix\Commerce\Gdpr\CommerceGdprHandler;
use Konventix\Commerce\Http\WebhookThrottle;
use Konventix\Commerce\Imports\CommerceImportSummary;
use Konventix\Commerce\Listeners\ConfirmDeferredSettlementOnOrderSettlementDeferred;
use Konventix\Commerce\Listeners\CreateOrderOnSettlementRequested;
use Konventix\Commerce\Listeners\IssueInvoiceOnOrderPaid;
use Konventix\Commerce\Listeners\Metrics\RecordCartMetrics;
use Konventix\Commerce\Listeners\Metrics\RecordCouponMetrics;
use Konventix\Commerce\Listeners\Metrics\RecordOrderMetrics;
use Konventix\Commerce\Listeners\Metrics\RecordPaymentMetrics;
use Konventix\Commerce\Listeners\Metrics\RecordPickupMetrics;
use Konventix\Commerce\Listeners\Metrics\RecordPickupReminderMetrics;
use Konventix\Commerce\Listeners\MoveCommerceDataOnAccountsMerged;
use Konventix\Commerce\Listeners\MoveCouponReservationsOnWaitlistEntryConverted;
use Konventix\Commerce\Listeners\NotifyOperatorsOnOrderSettlementDeferred;
use Konventix\Commerce\Listeners\NotifyOperatorsOnPaymentFailed;
use Konventix\Commerce\Listeners\NotifyOperatorsOnPaymentReversalRecorded;
use Konventix\Commerce\Listeners\NotifyOperatorsOnPaymentUnapplied;
use Konventix\Commerce\Listeners\NotifyOperatorsOnStockExhausted;
use Konventix\Commerce\Listeners\ProjectCheckInOnAdmissionCheckedIn;
use Konventix\Commerce\Listeners\ProjectEventSchedule;
use Konventix\Commerce\Listeners\ProjectEventStation;
use Konventix\Commerce\Listeners\ProjectIssuedAdmission;
use Konventix\Commerce\Listeners\ProjectRegistrationEvent;
use Konventix\Commerce\Listeners\RaiseCheckoutAbandonedNoticeOnOrderCancelled;
use Konventix\Commerce\Listeners\RefundUnitsOnRegistrationQuantityReduced;
use Konventix\Commerce\Listeners\ReleaseCouponRedemptionsOnOrderCancelled;
use Konventix\Commerce\Listeners\ReleaseCouponRedemptionsOnOrderRefunded;
use Konventix\Commerce\Listeners\ReleaseCouponRedemptionsOnRegistrationEnded;
use Konventix\Commerce\Listeners\ReleaseCouponRedemptionsOnWaitlistOfferExpired;
use Konventix\Commerce\Listeners\ReleaseInvoiceDocuments;
use Konventix\Commerce\Listeners\RemoveRegistrationEventOnRegistrationPurged;
use Konventix\Commerce\Listeners\SendOrderConfirmationOnOrderPlaced;
use Konventix\Commerce\Listeners\SendPaymentFailedMailOnPaymentFailed;
use Konventix\Commerce\Listeners\SendPaymentReceivedMailOnOrderPaid;
use Konventix\Commerce\Listeners\SendPaymentReversedMailOnPaymentReversed;
use Konventix\Commerce\Listeners\SendPickupCodeMailOnOrderPaid;
use Konventix\Commerce\Listeners\SpendCouponRedemptionsOnOrderPaid;
use Konventix\Commerce\Listeners\UnprojectCheckInOnAdmissionCheckInCancelled;
use Konventix\Commerce\Listeners\WithdrawPayableOnRegistrationEnded;
use Konventix\Commerce\Metrics\CommerceGauges;
use Konventix\Commerce\Metrics\CommerceMetrics;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Models\WaitingRoomSettings;
use Konventix\Commerce\Notices\AbandonedCheckoutSummary;
use Konventix\Commerce\Notices\CommerceNoticeSubject;
use Konventix\Commerce\Notices\OperationsNotices;
use Konventix\Commerce\Pricing\SettlementPaymentMethodCatalogue;
use Konventix\Commerce\Pricing\TaxCalculatorEndPrices;
use Konventix\Commerce\Queries\BookkeepingSettingsQuery;
use Konventix\Commerce\Queries\CommerceBrandSettingsQuery;
use Konventix\Commerce\Queries\CouponsQuery;
use Konventix\Commerce\Queries\OrdersQuery;
use Konventix\Commerce\Queries\ProductCategoriesQuery;
use Konventix\Commerce\Queries\ProductsQuery;
use Konventix\Commerce\Queries\RevenueQuery;
use Konventix\Commerce\Queries\SettlementAccountsQuery;
use Konventix\Commerce\Reconciliation\CommerceDriftSource;
use Konventix\Commerce\Search\CouponCodeSearchSource;
use Konventix\Commerce\Search\CouponSearchSource;
use Konventix\Commerce\Search\InvoiceSearchSource;
use Konventix\Commerce\Search\OrderSearchSource;
use Konventix\Commerce\Search\ProductCategorySearchSource;
use Konventix\Commerce\Search\ProductSearchSource;
use Konventix\Commerce\Settlement\BankTransferSettlementAdapter;
use Konventix\Commerce\Settlement\InvalidateSettlementSnapshots;
use Konventix\Commerce\Settlement\LocalHostedCheckoutAdapter;
use Konventix\Commerce\Settlement\ManualSettlementAdapter;
use Konventix\Commerce\Settlement\Mollie\DryRunMollieApi;
use Konventix\Commerce\Settlement\Mollie\MollieApi;
use Konventix\Commerce\Settlement\Mollie\MollieSettlementAdapter;
use Konventix\Commerce\Settlement\Mollie\SdkMollieApi;
use Konventix\Commerce\Settlement\NoPaymentSettlementAdapter;
use Konventix\Commerce\Settlement\NullSettlementAdapter;
use Konventix\Commerce\Settlement\OnSiteSettlementAdapter;
use Konventix\Commerce\Settlement\PspTimeouts;
use Konventix\Commerce\Settlement\SettlementAccountSnapshots;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Commerce\Settlement\Stripe\DryRunStripeApi;
use Konventix\Commerce\Settlement\Stripe\SdkStripeApi;
use Konventix\Commerce\Settlement\Stripe\StripeApi;
use Konventix\Commerce\Settlement\Stripe\StripeCredentials;
use Konventix\Commerce\Settlement\Stripe\StripeNotConfiguredException;
use Konventix\Commerce\Settlement\Stripe\StripeSettlementAdapter;
use Konventix\Commerce\Settlement\Unzer\DryRunUnzerApi;
use Konventix\Commerce\Settlement\Unzer\SdkUnzerApi;
use Konventix\Commerce\Settlement\Unzer\UnzerApi;
use Konventix\Commerce\Settlement\Unzer\UnzerSettlementAdapter;
use Konventix\Commerce\Storage\InvoiceStorageMigration;
use Konventix\Commerce\Targets\ProductTargetProvider;
use Konventix\Commerce\Targets\SettlementProviderTargetProvider;
use Konventix\Commerce\Tax\TaxCalculator;
use Konventix\Commerce\WaitingRoom\ArrayWaitingRoomStore;
use Konventix\Commerce\WaitingRoom\ClientCookie;
use Konventix\Commerce\WaitingRoom\CommerceWaitingRoomGate;
use Konventix\Commerce\WaitingRoom\RedisWaitingRoomStore;
use Konventix\Commerce\WaitingRoom\WaitingRoomStore;
use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Retention\RetentionCategoryRegistry;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\TopicAudience;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Notices\NoticeType;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Cookies\CookieDeclaration;
use Konventix\Platform\Cookies\CookieRegistry;
use Konventix\Platform\Dashboard\AttentionRegistry;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Data\PaymentMethodOptionData;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Platform\Enums\CookieCategory;
use Konventix\Platform\Features\BrandFeature;
use Konventix\Platform\Features\BrandFeatureRegistry;
use Konventix\Platform\Features\BrandSettingsCard;
use Konventix\Platform\Features\BrandSettingsCardRegistry;
use Konventix\Platform\Fulfillment\PickupHandover;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Pricing\CouponQuote;
use Konventix\Platform\Pricing\EndPriceCalculator;
use Konventix\Platform\Pricing\PaymentMethodCatalogue;
use Konventix\Platform\Pricing\PaymentMethodKeys;
use Konventix\Platform\Reconciliation\DriftSource;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Shop\ShopCatalogue;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Platform\Storage\StorageMigrationRegistry;
use Konventix\Platform\Targets\TargetDirectory;
use Konventix\Platform\WaitingRoom\WaitingRoomGate;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationPurged;
use Konventix\Registration\Events\RegistrationQuantityReduced;
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Registration\Events\RegistrationSettlementRequested;
use Konventix\Registration\Events\RegistrationStandingAnnounced;
use Konventix\Registration\Events\RegistrationSubmitted;
use Konventix\Registration\Events\WaitlistEntryConverted;
use Konventix\Registration\Events\WaitlistOfferExpired;
use Konventix\Resources\Events\StationChanged;
use Laravel\Pennant\Feature;
use Spatie\Prometheus\Facades\Prometheus;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class CommerceServiceProvider extends ModuleServiceProvider
{
    /**
     * F5b/F5c (ADR-0087): where the goods of a pickup order are collected and
     * what the guest brings, one block shared by every mail that speaks of the
     * order's pickup — the order confirmation, the bank-transfer confirmation,
     * the payment-received mail, the pickup-code mail and the reminder. Point
     * (or the operator's address), the forfeit note (D-COM-29), the pickup code
     * (or the promise that it follows the payment) and the photo-ID line for
     * 16/18 goods (D-COM-33). Every directive on a line of its own (the Blade
     * trap in `.ai/rules/app-modules-src.md`) and every condition one field
     * and at most one comparison (Messaging's `TemplateOverrideGuard`:
     * `TemplateRegistryTest` round-trips every default through it). Nothing for an order without
     * goods to collect (`fulfillmentType` `none`). Expects `fulfillmentType`,
     * `pickupPointName`, `pickupAddress`, `pickupCode` and `minimumAge`.
     */
    private const string FULFILLMENT_MAIL_DE = <<<'BLADE'
        @if ($fulfillmentType === 'pickup_at_event')
        <p><strong>Abholung bei der Veranstaltung</strong></p>
        @if ($pickupPointName)
        <p>Du holst deine Bestellung bei der Veranstaltung an der Abholstation
        <strong>{{ $pickupPointName }}</strong> ab.</p>
        @else
        <p>Du holst deine Bestellung bei der Veranstaltung ab; die Abholstation
        nennen wir dir rechtzeitig vorher.</p>
        @endif
        <p>Was bis zum Ende der Veranstaltung nicht abgeholt ist, verfällt.</p>
        @endif
        @if ($fulfillmentType === 'pickup')
        <p><strong>Abholung beim Veranstalter</strong></p>
        @if ($pickupAddress)
        <p>Du holst deine Bestellung hier ab: {{ $pickupAddress }}</p>
        @else
        <p>Wo du deine Bestellung abholst, sagt dir der Veranstalter.</p>
        @endif
        @endif
        @if ($fulfillmentType !== 'none')
        @if ($pickupCode)
        <p>Dein Abholcode: <strong>{{ $pickupCode }}</strong><br>
        Zeig ihn bei der Abholung vor oder lass den QR-Code scannen; wer den Code zeigt,
        bekommt die Ware.</p>
        @else
        <p>Deinen Abholcode bekommst du in einer eigenen Mail, sobald deine Bestellung bezahlt ist.</p>
        @endif
        @if ($minimumAge)
        <p>Ein Teil der Ware ist erst ab {{ $minimumAge }} Jahren. Bring bitte einen Ausweis
        mit: Bei der Übergabe wird das Alter geprüft.</p>
        @endif
        @endif

        BLADE;

    private const string FULFILLMENT_MAIL_EN = <<<'BLADE'
        @if ($fulfillmentType === 'pickup_at_event')
        <p><strong>Pickup at the event</strong></p>
        @if ($pickupPointName)
        <p>You collect your order at the event, at the pickup point
        <strong>{{ $pickupPointName }}</strong>.</p>
        @else
        <p>You collect your order at the event; we will tell you the pickup
        point in good time.</p>
        @endif
        <p>Goods not collected by the end of the event are forfeited.</p>
        @endif
        @if ($fulfillmentType === 'pickup')
        <p><strong>Pickup at the organiser</strong></p>
        @if ($pickupAddress)
        <p>You collect your order here: {{ $pickupAddress }}</p>
        @else
        <p>The organiser will tell you where to collect your order.</p>
        @endif
        @endif
        @if ($fulfillmentType !== 'none')
        @if ($pickupCode)
        <p>Your pickup code: <strong>{{ $pickupCode }}</strong><br>
        Show it when you collect, or have the QR code scanned; whoever shows the
        code gets the goods.</p>
        @else
        <p>You will get your pickup code in a separate mail as soon as your order is paid.</p>
        @endif
        @if ($minimumAge)
        <p>Part of the goods is for people aged {{ $minimumAge }} or over. Please bring
        photo ID: the age is checked when the goods are handed over.</p>
        @endif
        @endif

        BLADE;

    /**
     * Core module: always active for every brand, never gated.
     */
    protected bool $gateable = false;

    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'commerce';
    }

    /**
     * ADR-0045: the shop's own starting point — viewing and managing the
     * catalogue and its waiting room plus the orders it produces, without every other Commerce
     * capability (invoicing, refunds, settlement accounts) a shop manager
     * has no business touching.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of(
                'commerce.shop-manager',
                'Shop Manager',
                Permission::ViewProducts,
                Permission::ManageProducts,
                Permission::ManageWaitingRoom,
                Permission::ViewOrders,
            ),
        ];
    }

    /**
     * `parent::boot()` first — the route files it loads carry the
     * `throttle:commerce-webhooks` middleware the limiter below names, and
     * the limiter itself is resolved per request, not at registration.
     */
    public function boot(): void
    {
        parent::boot();

        $this->registerMetrics();
        $this->configureRateLimiting();
    }

    /**
     * The PSP webhook throttle (#71, #178): limit, key and refusal live in
     * `WebhookThrottle`, which explains why each is what it is.
     *
     * `coupon-apply` (coupons spec §12): applying a code — on the cart, and
     * in the invoice-type registration preview — is the one place a code
     * can be guessed, so it is slow for an account: ten a minute, keyed by
     * user id (every route is behind `auth`). The address only gets a
     * generous ceiling (120 a minute): a LAN venue's attendees share one
     * public address, and a tight per-address bucket would throttle the
     * whole hall.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for(WebhookThrottle::LIMITER, fn (Request $request): Limit => app(WebhookThrottle::class)->limit($request));

        // The door cash desk (#360): 120 requests a minute per signed-in person (search,
        // booking and reload share it at a busy desk); its own bucket, so the desk
        // and the scanner never starve each other.
        RateLimiter::for('commerce-pos', static fn (Request $request): Limit => Limit::perMinute(120)
            ->by('commerce-pos:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        RateLimiter::for('commerce-pos-poll', static fn (Request $request): Limit => Limit::perMinute(240)
            ->by('commerce-pos-poll:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        // F5d: the pickup console's reads and writes, including its 15 s refresh.
        RateLimiter::for('commerce-pickups', static fn (Request $request): Limit => Limit::perMinute(240)
            ->by('commerce-pickups:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        RateLimiter::for('coupon-apply', static fn (Request $request): array => [
            Limit::perMinute(10)->by('coupon-apply:user:'.(string) ($request->user()?->getAuthIdentifier() ?? 'guest')),
            Limit::perMinute(120)->by('coupon-apply:ip:'.(string) $request->ip()),
        ]);
    }

    /** Commerce's revenue card in the dashboard's trends zone (step-5 §6). */
    protected function registerDashboardCards(DashboardCards $cards): void
    {
        $cards->add(new DashboardCard(
            key: 'commerce.revenue',
            module: 'commerce',
            zone: DashboardCard::ZONE_TRENDS,
            component: 'commerce/dashboard/RevenueCard',
            endpoint: 'admin.dashboard.commerce.revenue',
            query: RevenueQuery::class,
            order: 10,
        ));
    }

    /** Commerce's "needs attention" items (step-5 §6): overdue Vorkasse, payments pending. */
    protected function registerAttentionProviders(AttentionRegistry $registry): void
    {
        $registry->add(new OverdueSettlementAttention);
        $registry->add(new PendingSettlementAttention);
    }

    /**
     * Commerce's metrics (ADR-0059): catalogue entries here, listeners
     * above, gauges in CommerceGauges. The host never learns these names.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...CommerceMetrics::definitions());

        Prometheus::registerCollectorClasses([CommerceGauges::class]);
    }

    /**
     * ADR-0047 point 5: Commerce is Core and cannot be switched off, so the
     * waiting room in front of the shop and the registration forms is a
     * per-brand Pennant feature instead of a module gate, off until a brand
     * opts in. The shop itself stopped being one (ADR-0080).
     */
    protected function registerFeatures(): void
    {
        Feature::define('commerce:waiting-room', fn (): bool => false);
    }

    /**
     * Declares the feature above with Platform's `BrandFeatureRegistry`
     * so the brand page's Features card has something to list.
     */
    protected function registerBrandFeatures(): void
    {
        $this->app->make(BrandFeatureRegistry::class)->register(
            new BrandFeature(
                name: 'commerce:waiting-room',
                label: 'Waiting room',
                description: 'Holds arrivals in a queue and admits them in batches so a rush cannot oversell.',
                module: self::moduleName(),
                // The brand edit page's own extension point (ADR-0047
                // point 5, `Platform\Features\BrandFeature`'s doc), not a
                // `SlotRegistry` slot: `SlotRegistry`'s feature gate reads
                // the *ambient* `BrandContext::current()`, which the admin
                // host never resolves (ADR-0029) — this closure instead
                // receives the route-bound `Brand` explicitly, the same
                // brand `BrandAdminController::edit()` already has.
                settingsComponent: 'commerce/admin/WaitingRoomSettingsCard',
                settingsProps: static fn (Brand $brand): array => [
                    'brandId' => $brand->getKey(),
                    'settings' => WaitingRoomSettingsData::ofModel(
                        WaitingRoomSettings::forBrand($brand->getKey()),
                    )->toArray(),
                ],
            ),
        );
    }

    /**
     * The Commerce settings card on the brand edit page (#434, ADR-0057
     * point 4): the payment (repayment) window and, since ADR-0091, the
     * default payment method. It is a brand policy, so it lives where brand
     * people work, not on the operator-only settlement-accounts page. The
     * card shows only to a viewer who may save it
     * (`UpdateCommerceBrandSettings`); the props are read through
     * `CommerceBrandSettingsQuery`, and the methods the default may be
     * picked from through Platform's `PaymentMethodCatalogue` — the
     * connectable providers with whether the brand offers each one now,
     * never invoice (D-COM-37).
     */
    protected function registerBrandSettingsCards(): void
    {
        $this->app->make(BrandSettingsCardRegistry::class)->register(
            new BrandSettingsCard(
                component: 'commerce/admin/CommerceBrandSettingsCard',
                props: static function (Brand $brand): ?array {
                    $dispatcher = app(ActionDispatcher::class);

                    if (! $dispatcher->can(UpdateCommerceBrandSettings::class, $brand)) {
                        return null;
                    }

                    $row = $dispatcher
                        ->query(CommerceBrandSettingsQuery::class, [(string) $brand->getKey()])
                        ->first();

                    return [
                        'brandId' => $brand->getKey(),
                        'settings' => CommerceBrandSettingsData::ofRow($row)->toArray(),
                        'paymentMethods' => array_values(array_map(
                            static fn (PaymentMethodOptionData $option): array => $option->toArray(),
                            array_filter(
                                app(PaymentMethodCatalogue::class)->forBrand((string) $brand->getKey()),
                                static fn (PaymentMethodOptionData $option): bool => $option->key !== PaymentMethodKeys::INVOICE,
                            ),
                        )),
                    ];
                },
            ),
        );
    }

    /**
     * The waiting room's ticket cookie (ADR-0047 point 5) and its browser
     * cookie `wr_client` (#133, `ClientCookie`). The ticket cookie's name carries
     * the brand id (`TicketCookie::name()`), so the declared name here is a
     * pattern, not a literal value — the same idiom Platform's own
     * `registerCookies()` uses for the brand-prefixed session cookie.
     */
    protected function registerCookies(): void
    {
        $this->app->make(CookieRegistry::class)->register(
            new CookieDeclaration('waiting_room_*', 'Your place in the queue while a sale is busy.', CookieCategory::Necessary, '30 minutes', 'commerce'),
            new CookieDeclaration(ClientCookie::NAME, 'Recognises this browser in the waiting room, so a network shared by many people is not counted as one visitor.', CookieCategory::Necessary, '1 year', 'commerce'),
        );
    }

    /**
     * Commerce participates exactly when a registration type declares a
     * settlement that moves money (ADR-0026): this listener is the module's
     * entire inbound surface today.
     */
    protected function registerListeners(): void
    {
        // `BrandShopCatalogue`'s answer is cached per brand (0.24.0 §4a);
        // a product's publish-state change bumps the brand.
        Product::observe(InvalidateShopVisibility::class);

        // The shop's product DTOs and slug map (0.24.2 A2), in the `shop` scope.
        Product::observe(InvalidateShopCatalogue::class);
        ProductVariant::observe(InvalidateShopCatalogue::class);
        // F5a: a category's name, order or description is part of the shop page.
        ProductCategory::observe(InvalidateShopCatalogue::class);

        // Offerable settlement accounts per brand (0.24.2 A5), scope `settlement`.
        SettlementAccount::observe(InvalidateSettlementSnapshots::class);

        Event::listen(RegistrationSettlementRequested::class, CreateOrderOnSettlementRequested::class);

        // D-REG-15: a confirmed registration bought fewer units, so the
        // money for exactly those goes back. Queued with `$afterCommit`,
        // which is load-bearing: Admission's synchronous listener on the
        // same event throws when too few admissions are free, and the
        // rollback that follows drops this job's push before it is ever
        // made (`ReduceRegistrationQuantity`'s docblock).
        Event::listen(RegistrationQuantityReduced::class, RefundUnitsOnRegistrationQuantityReduced::class);

        // ADR-0081: an ended registration can no longer be paid.
        Event::listen(RegistrationCancelled::class, WithdrawPayableOnRegistrationEnded::class);
        Event::listen(RegistrationRejected::class, WithdrawPayableOnRegistrationEnded::class);

        // Spec §7: a coupon use's life follows its order, registration and
        // waitlist entry (ADR-0079). R9 decides which cancellations release.
        Event::listen(OrderPaid::class, SpendCouponRedemptionsOnOrderPaid::class);
        Event::listen(OrderCancelled::class, ReleaseCouponRedemptionsOnOrderCancelled::class);
        Event::listen(OrderRefunded::class, ReleaseCouponRedemptionsOnOrderRefunded::class);
        Event::listen(RegistrationCancelled::class, ReleaseCouponRedemptionsOnRegistrationEnded::class);
        Event::listen(RegistrationRejected::class, ReleaseCouponRedemptionsOnRegistrationEnded::class);
        Event::listen(WaitlistOfferExpired::class, ReleaseCouponRedemptionsOnWaitlistOfferExpired::class);

        // Spec §6: a converted waitlist entry's codes follow it to the
        // registration, before its settlement request is placed.
        Event::listen(WaitlistEntryConverted::class, MoveCouponReservationsOnWaitlistEntryConverted::class);

        // The ADR-0037 read model. D-COM-15 forbids Commerce querying
        // Admission's tables, so this projection is the *only* way the refund
        // guard can know a registration was used.
        Event::listen(AdmissionCheckedIn::class, ProjectCheckInOnAdmissionCheckedIn::class);
        Event::listen(AdmissionCheckInCancelled::class, UnprojectCheckInOnAdmissionCheckInCancelled::class);
        Event::listen(AdmissionOwnershipAnnounced::class, [ProjectCheckInOnAdmissionCheckedIn::class, 'handleOwnershipAnnounced']);

        // #359 (R7): which event a registration belongs to, so an order can
        // be linked to its event without reading the binding-context bag.
        // The announce event is projection-only (backfill).
        Event::listen(RegistrationSubmitted::class, [ProjectRegistrationEvent::class, 'handleSubmitted']);
        Event::listen(RegistrationStandingAnnounced::class, [ProjectRegistrationEvent::class, 'handleStandingAnnounced']);
        // D-CHK-06: the link of a purged abandoned checkout goes with it.
        Event::listen(RegistrationPurged::class, RemoveRegistrationEventOnRegistrationPurged::class);

        // #360: the issued-admission read model the POS page polls after a
        // booking. The announce event is projection-only (backfill).
        Event::listen(AdmissionIssued::class, [ProjectIssuedAdmission::class, 'handleIssued']);
        Event::listen(AdmissionOwnershipAnnounced::class, [ProjectIssuedAdmission::class, 'handleAnnounced']);
        Event::listen(AdmissionRevoked::class, [ProjectIssuedAdmission::class, 'handleRevoked']);

        // F5b (ADR-0087, D-COM-25): the stations of the events' hall plans,
        // so an event's pickup point resolves from Commerce's own read model.
        Event::listen(StationChanged::class, ProjectEventStation::class);

        // F5c (D-COM-32): when an event starts, for the reminder the day
        // before. Replayable with `event:replay-details --with-state`.
        Event::listen(EventCreated::class, [ProjectEventSchedule::class, 'handleCreated']);
        Event::listen(EventRescheduled::class, [ProjectEventSchedule::class, 'handleRescheduled']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSchedule::class, 'handleDetailsUpdated']);
        Event::listen(EventCancelled::class, [ProjectEventSchedule::class, 'handleCancelled']);

        // ADR-0048: a paid order gets its Rechnung the moment it is paid —
        // card-paid registrations and every cart order got no document
        // before this.
        Event::listen(OrderPaid::class, IssueInvoiceOnOrderPaid::class);

        // Spec §5.1, ruling A1: an open invoice the payer already holds,
        // paid by this payment, confirmed to the payer. Queued after the
        // commit (#718), so it reads the snapshot MarkInvoicePaid wrote
        // whatever the registration order; the invoice above stays in the
        // transaction because a paid order must have its Rechnung (ADR-0048).
        Event::listen(OrderPaid::class, SendPaymentReceivedMailOnOrderPaid::class);

        // F5c (D-COM-22): a paid pickup order's payer gets the code, whichever
        // way it was paid. Queued after the commit, so independent of the
        // order of the listeners above.
        Event::listen(OrderPaid::class, SendPickupCodeMailOnOrderPaid::class);

        // ADR-0071 point 5: a bank transfer start issues its Rechnung at
        // placement (the invoice number is the payment reference) and the
        // payer is told how to pay — both off Commerce's own event.
        Event::listen(OrderSettlementDeferred::class, ConfirmDeferredSettlementOnOrderSettlementDeferred::class);
        Event::listen(OrderSettlementDeferred::class, NotifyOperatorsOnOrderSettlementDeferred::class);

        // ADR-0048 point 3: the module that owns an event owns its mail —
        // a cart checkout's own confirmation, a failed payment explained to
        // the payer, and the shop manager told about both a sold-out
        // variant and a payment that did not go through.
        Event::listen(OrderPlaced::class, SendOrderConfirmationOnOrderPlaced::class);
        // D-CHK-02/-03 (#649): an abandoned attempt raises
        // `PaymentAttemptAbandoned` instead, which no mail and no notice
        // listens to — only the metrics below.
        Event::listen(PaymentFailed::class, SendPaymentFailedMailOnPaymentFailed::class);
        Event::listen(StockExhausted::class, NotifyOperatorsOnStockExhausted::class);
        Event::listen(PaymentFailed::class, NotifyOperatorsOnPaymentFailed::class);

        // ADR-0057 point 8: both sides of a reversal. The operator hears
        // about every row that means something — an opened dispute, a final
        // return or lost dispute — off the module-internal
        // `PaymentReversalRecorded`; the payer hears about the money leaving
        // again off the cross-domain `PaymentReversed`, which fires only
        // when a reversal is final. A won dispute produces neither.
        Event::listen(PaymentReversalRecorded::class, NotifyOperatorsOnPaymentReversalRecorded::class);
        Event::listen(PaymentReversed::class, SendPaymentReversedMailOnPaymentReversed::class);

        // ADR-0057 point 9 / #6: money for an order the grace sweep already
        // cancelled. Operators only — what happens next is their decision.
        Event::listen(PaymentUnapplied::class, NotifyOperatorsOnPaymentUnapplied::class);

        // D-NTF-08 (#649 AP5): an order that ended as an abandoned checkout is
        // one entry of the 08:00 summary, never a page of its own.
        Event::listen(OrderCancelled::class, RaiseCheckoutAbandonedNoticeOnOrderCancelled::class);

        // #285: an account merge moves orders and carts to the surviving
        // payer, inside the merge transaction. Ungated.
        Event::listen(AccountsMerged::class, MoveCommerceDataOnAccountsMerged::class);

        // ADR-0059: Commerce's own metrics, from its own events.
        Event::listen([OrderPlaced::class, OrderPaid::class, OrderCancelled::class], RecordOrderMetrics::class);
        Event::listen([CouponRedeemed::class, CouponRedemptionReleased::class], RecordCouponMetrics::class);
        Event::listen([PaymentReceived::class, PaymentFailed::class, PaymentAttemptAbandoned::class, PaymentReversalRecorded::class], RecordPaymentMetrics::class);
        Event::listen([CartExpired::class, StockExhausted::class], RecordCartMetrics::class);
        Event::listen([OrderLinePrepared::class, OrderLineHandedOver::class], RecordPickupMetrics::class);
        Event::listen(PickupReminderSent::class, RecordPickupReminderMetrics::class);

        // #699: the release of archived invoice documents after §147 AO's ten
        // years. Registered so the console can offer the category and the dry-run
        // report can count it; it acts only with a rule AND
        // `commerce.invoice_release.enabled`, and never before the ten years.
        Event::listen(RetentionPeriodElapsed::class, ReleaseInvoiceDocuments::class);
        $this->app->make(RetentionCategoryRegistry::class)->register(ReleaseInvoiceDocuments::CATEGORY, RetentionClockStart::RecordAge, ReleaseInvoiceDocuments::class, 120);
    }

    /**
     * The settlement-adapter registry (ADR-0007). Registered as a singleton so
     * providers can be added by other slices without touching call sites —
     * Stripe and Mollie (Slice 7b) become two `register()` lines rather than
     * a rewrite of every place money is settled.
     */
    protected function registerBindings(): void
    {
        // #172: Commerce's side of the read-model reconciliation.
        $this->app->tag([CommerceDriftSource::class], DriftSource::TAG);

        $this->app->tag([CommerceImportSummary::class], 'konventix.import-summary');

        // ADR-0087 point 6: the entrance app hands pickups over through
        // Platform's `PickupHandover`; Commerce is the one binding.
        $this->app->tag([CommercePickupHandover::class], PickupHandover::TAG);

        // The cart badge count is memoised per request object (0.24.2 B10).
        $this->app->scoped(CartSummary::class);

        $this->app->singleton(SettlementAdapterRegistry::class, function (): SettlementAdapterRegistry {
            $registry = new SettlementAdapterRegistry;

            $registry->register(SettlementAccount::PROVIDER_MANUAL, ManualSettlementAdapter::class);

            // `null` is the honest "no PSP connected" adapter everywhere in
            // production — it cannot host a checkout, so a cart never
            // reaches PlaceOrderFromCart's `ProvidesHostedCheckout` branch
            // for it (CartCheckoutRefusedException::noOnlinePayment()).
            // `local`/`testing` swap in LocalHostedCheckoutAdapter instead
            // (ADR-0047 point 6): a k6 rush against a seeded demo brand has
            // nothing to onboard a real PSP with, but still needs to
            // exercise the shop's actual checkout path end to end. See that
            // class's docblock for why this is scoped this narrowly.
            $registry->register(
                SettlementAccount::PROVIDER_NULL,
                $this->app->environment('local', 'testing') ? LocalHostedCheckoutAdapter::class : NullSettlementAdapter::class,
            );

            $registry->register(SettlementAccount::PROVIDER_STRIPE, StripeSettlementAdapter::class);
            $registry->register(SettlementAccount::PROVIDER_MOLLIE, MollieSettlementAdapter::class);
            $registry->register(SettlementAccount::PROVIDER_UNZER, UnzerSettlementAdapter::class);

            // ADR-0071: payer-selectable, booked by a person — no PSP, no
            // webhook, never in `CommerceMetrics::WEBHOOK_PROVIDERS`.
            $registry->register(SettlementAccount::PROVIDER_BANK_TRANSFER, BankTransferSettlementAdapter::class);
            $registry->register(SettlementAccount::PROVIDER_ON_SITE, OnSiteSettlementAdapter::class);
            // Spec §8: a €0 order settles without a provider — never offered,
            // never a connected account, only ever written by PlaceOrderFromCart.
            $registry->register(SettlementAccount::PROVIDER_NONE, NoPaymentSettlementAdapter::class);

            return $registry;
        });

        // How long a PSP call may take and how often it is retried (0.24.0).
        // Read per resolution: it is three integers, and a fresh read is what
        // lets a test change them.
        $this->app->bind(PspTimeouts::class, fn (): PspTimeouts => PspTimeouts::fromConfig());

        // Stripe's HTTP client is process-global in the SDK: `ApiRequestor`
        // keeps one static instance for every `StripeClient`, and there is no
        // per-client way to hand it another. A singleton here, so the curl
        // handle — and with it the kept-alive connection to Stripe — survives
        // from one call to the next, as the SDK's own default instance does.
        // Safe under Octane because nothing in it is per request: the two
        // timeouts come from config and are the same for every brand and
        // every request a worker serves.
        $this->app->singleton(CurlClient::class, function (): CurlClient {
            $timeouts = $this->app->make(PspTimeouts::class);

            return new CurlClient()
                ->setConnectTimeout($timeouts->connectSeconds)
                ->setTimeout($timeouts->totalSeconds);
        });

        // Mollie and Unzer have no platform credential (ADR-0039): the
        // brand's own key travels with every call, so the bindings need no
        // config beyond the timeouts, which the container injects.
        //
        // While a request runs dry (#735) all three providers resolve to a
        // refusing implementation: the one central stop for a refund or a
        // checkout session, so no Action has to remember to check.
        $dryRun = fn (): bool => $this->app->make(DryRunContext::class)->active();
        $this->app->bind(MollieApi::class, fn () => $dryRun() ? new DryRunMollieApi : $this->app->make(SdkMollieApi::class));
        $this->app->bind(UnzerApi::class, fn () => $dryRun() ? new DryRunUnzerApi : $this->app->make(SdkUnzerApi::class));

        // Scoped, not bound fresh per resolution: the console asks the same
        // question eight times to render one card and once more per
        // Stripe-enabled brand (`SettlementAccount::isOffered()`), and the
        // settings row cannot change inside a request. `scoped()` rather than
        // `singleton()` because Octane clears scoped instances between
        // requests, so a key rotated in the console is live for the next one —
        // see the class's own doc.
        $this->app->scoped(StripeCredentials::class);
        $this->app->scoped(SettlementAccountSnapshots::class);

        // The one place the Stripe key is resolved (ADR-0058 point 2):
        // `StripeCredentials` answers row-before-environment, and every
        // call is made on this instance's own account — no Connect, no
        // `Stripe-Account` header. Bound lazily: the key is only required
        // the moment something actually calls Stripe.
        //
        // It throws on the **secret key alone**, deliberately narrower than
        // `StripeCredentials::configured()`, which also wants the webhook
        // signing secret: a refund and the reconciliation sweep need only the
        // key, and refusing to build a client without a signing secret would
        // turn a half-configured instance into an outage instead of a closed
        // door on new checkouts.
        //
        // Nothing catches the exception. It does not need catching on the
        // paths that matter: a payer never reaches here, because
        // `SettlementAccount::isOffered()` requires the pair before Stripe is
        // offered at all and `CheckoutController` re-checks it on submit, and
        // the console never provokes a client — it reads `StripeSetupData` and
        // names the missing half itself. What is left is the message, for
        // whoever meets this in a log, a failed job or a console command; the
        // typed class keeps that message findable (#194).
        $this->app->bind(StripeApi::class, function () use ($dryRun): StripeApi {
            if ($dryRun()) {
                return new DryRunStripeApi;
            }

            $secret = $this->app->make(StripeCredentials::class)->secret();

            if ($secret === null) {
                throw StripeNotConfiguredException::missingPlatformKey();
            }

            // Set on every resolution, but always to the same singleton:
            // whatever else in the process touched the SDK's static slot,
            // a Stripe call made through this seam runs on these timeouts.
            ApiRequestor::setHttpClient($this->app->make(CurlClient::class));

            return new SdkStripeApi(new StripeClient([
                'api_key' => $secret,
                // Per client, not `Stripe::setMaxNetworkRetries()`: the
                // global would also govern any static SDK call. The retry
                // reuses the request's idempotency key, which `SdkStripeApi`
                // sets on every write.
                'max_network_retries' => $this->app->make(PspTimeouts::class)->retries,
            ]));
        });

        // The waiting room (ADR-0047 point 5). ArrayWaitingRoomStore is a
        // singleton — safe only because it holds no request-scoped state,
        // just the queue's own (see its own doc) — and must only ever be
        // bound for `WAITING_ROOM_STORE=array` (phpunit.xml). Everything
        // else binds RedisWaitingRoomStore, a fresh instance per
        // resolution: it holds no state of its own, Redis does.
        $this->app->singleton(ArrayWaitingRoomStore::class);

        $this->app->bind(WaitingRoomStore::class, fn (): WaitingRoomStore => config('commerce.waiting_room.store') === 'array'
            ? $this->app->make(ArrayWaitingRoomStore::class)
            : new RedisWaitingRoomStore);

        // Platform's contract, Commerce's queue (ADR-0047 point 5) — every
        // module standing behind the door resolves this through Platform's
        // `ensure-waiting-room` alias, never this binding directly.
        $this->app->bind(WaitingRoomGate::class, CommerceWaitingRoomGate::class);

        // Platform's contract, Commerce's catalogue (ADR-0080) — Identity's
        // welcome mail and this module's own "Shop" entry ask it whether a
        // brand has anything to show.
        $this->app->bind(ShopCatalogue::class, BrandShopCatalogue::class);

        // Platform's contract, Commerce's arithmetic (#234, D-COM-20) — the
        // same inversion, one line down. A module with a public price to
        // print resolves `EndPriceCalculator` and never imports
        // `Commerce\Tax\*`, which ADR-0004 forbids and `ArchitectureTest`
        // enforces. `bind`, not `singleton`: it is stateless and cheap, and
        // a fresh instance per resolution cannot carry one request's brand
        // into the next under Octane.
        $this->app->bind(EndPriceCalculator::class, TaxCalculatorEndPrices::class);

        // Platform's contract, Commerce's coupons (coupons spec §6, #440) —
        // the invoice-type registration form previews and reserves codes
        // through it without importing Commerce. `bind` for the reason above.
        $this->app->bind(CouponQuote::class, CommerceCouponQuote::class);

        // Platform's contract, Commerce's accounts (ADR-0091 point 5) — the
        // registration-type editor lists the payment methods a type may
        // enable through it, and never reads `settlement_accounts`. `bind`
        // for the reason above.
        $this->app->bind(PaymentMethodCatalogue::class, SettlementPaymentMethodCatalogue::class);
    }

    /**
     * The GoBD invoice archive (ADR-0043). Copies are verified against the
     * sha256 sealed onto each invoice, so a migration proves the archived
     * bytes rather than merely moving them (ADR-0031).
     */
    protected function registerStorageMigrations(): void
    {
        $this->app->make(StorageMigrationRegistry::class)->register(new InvoiceStorageMigration);
    }

    /**
     * Export by the payer column (ADR-0044); erase nothing — see the handler.
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new CommerceGdprHandler);
    }

    /**
     * The daily dunning sweep. Scheduled here rather than in a central kernel
     * — module wiring never goes into a central provider (ADR-0003).
     */
    protected function registerSchedule(): void
    {
        // Registered explicitly rather than relying on a discovery convention:
        // modular auto-discovers nothing under a module's `src/Console`, and a
        // sweep that silently fails to register would look like "no invoices
        // are overdue" rather than like a bug.
        if ($this->app->runningInConsole()) {
            $this->commands([RunDunningSweep::class, ReportInvoiceRetention::class, ExpireCartsCommand::class, ExpireRegistrationOrdersCommand::class, WaitingRoomTick::class, ProbeInvoiceNumbering::class, ReconcilePayments::class, CancelUnpaidReversals::class, VerifyInvoiceDocuments::class, BrandsWithoutPayment::class, BackfillOrderEvents::class, RemindPickupOrdersCommand::class, PurgeAbandonedCheckoutsCommand::class, ReclassifyAbandonedOrdersCommand::class, RefundAttemptsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(RunDunningSweep::class)->dailyAt('07:00');

            // Reports only (ADR-0043 point 9). Daily rather than at boot:
            // under Octane "boot" is every worker start, which would make it
            // noise instead of a control.
            $schedule->command(ReportInvoiceRetention::class)->dailyAt('07:15');

            // The provider reconciliation #71 asks for, split by the two
            // questions it asks. Hourly for the pending one: a lost
            // notification leaves an order unpaid on every screen while the
            // money has moved, and a payer who has paid must not wait a day
            // to see it. Daily for the settled one (ADR-0057 point 7): a
            // chargeback is a fact that changes at most once, and re-reading
            // ninety days of settled payments hourly would spend one
            // provider call per settled payment per hour to learn nothing.
            // `withoutOverlapping()` because a brand with a long backlog
            // must not stack a second sweep's provider calls on top of the
            // first's — the two entries carry different command strings, so
            // they take different mutexes and never block each other.
            // The mutex lifetimes (#712): the pending sweep makes one provider call
            // per open payment, so it gets an hour, the cadence; the settled one
            // re-reads ninety days and gets two. A lock must outlast a healthy run
            // or two runs overlap, and must not outlive a hard kill by a day.
            $schedule->command(ReconcilePayments::class, ['--pending'])->hourly()->withoutOverlapping(60);
            $schedule->command(ReconcilePayments::class, ['--settled'])->dailyAt('06:40')->withoutOverlapping(120);

            // ADR-0057 point 4's deadline sweep, in the morning beside the
            // dunning sweep it hands checked-in orders to. Daily because
            // `repay_due_on` is a date: a more frequent run would ask the
            // same question repeatedly to reach the same answer.
            $schedule->command(CancelUnpaidReversals::class)->dailyAt('07:05');

            // A cart's twenty-minute reservation (ADR-0047, Task 9) needs a
            // sweep on the same cadence as the waitlist offer expiry it
            // mirrors — fifteen minutes is frequent enough that stock a
            // person abandoned comes back well within a rush.
            // `withoutOverlapping()` (Task 9 review minor): a rush that
            // makes one run take longer than fifteen minutes must not stack
            // a second run on top of it.
            // Offset from the other sweeps and from the minute and five-minute jobs (E23).
            $schedule->command('commerce:expire-carts')->cron('3,18,33,48 * * * *')->withoutOverlapping(15);

            // The same question for an order that never had a cart (#131):
            // a direct registration order placed straight from the
            // settlement request (the shape before ADR-0080) had no cart, and nothing swept
            // it, so an unpaid `instant` registration held its quota
            // forever. Same cadence and same window as the sweep above,
            // because it is the same deadline seen from the other side.
            // Offset from the other sweeps and from the minute and five-minute jobs (E23).
            $schedule->command('commerce:expire-registration-orders')->cron('8,23,38,53 * * * *')->withoutOverlapping(15);

            // The waiting room's own heartbeat (ADR-0047 point 5, Task 13):
            // every minute, stagger up to twelve admission batches per busy
            // brand across that minute. `withoutOverlapping()` for the same
            // reason as the sweep above — a slow run must not stack a
            // second tick's dispatches on top of the first's.
            $schedule->command(WaitingRoomTick::class)->everyMinute()->withoutOverlapping(10);

            // F5c (D-COM-32): the pickup reminder is due at 09:00 on the
            // event's own clock, so the sweep runs every quarter hour and
            // asks each event's zone. Offset from the other sweeps.
            // `withoutOverlapping(15)`: the mutex expires after one cadence, so a
            // run that was killed cannot silence the reminders for a day (the
            // default lock lives 24 hours). Overlap is harmless anyway — the
            // order's stamp is taken under its row lock.
            $schedule->command(RemindPickupOrdersCommand::class)->cron('11,26,41,56 * * * *')->withoutOverlapping(15);

            // D-CHK-06 (#649): abandoned checkouts go after thirty days. Daily
            // and at night, off the quarter-hour sweeps and the morning
            // money jobs; the retention is days, so a once-a-day run is as
            // exact as it needs to be.
            $schedule->command(PurgeAbandonedCheckoutsCommand::class)->dailyAt('03:17')->withoutOverlapping(60);
        });
    }

    /**
     * The invoice mail (SPEC.md "Does not own" — sending is Messaging's;
     * this module only declares what its mail says). The mail is sent in the
     * invoice's own frozen `locale` (ADR-0068 §6), so it always speaks the
     * language of the document it carries — including to an account-less
     * billing party, whose own preference nobody knows.
     *
     * ADR-0048: two template keys, not one branching on `$paid` — a per-
     * brand override of either wording (`TemplateOverride`) then stays a
     * plain template with no conditional of its own. `commerce.invoice-issued`
     * stays the open-invoice wording exactly as before; `commerce.invoice-paid`
     * is the ADR-0048 paid wording. `SendInvoiceMail` picks the key from
     * `Invoice::isPaid()`. See `.ai/rules/app-modules-src.md` for why a
     * template string branching on `@if($paid)…@else…@endif` is fragile
     * regardless: `TemplateRenderer` runs both subject and body through
     * `Blade::render()`, and Blade only recognises a directive glued
     * directly to the preceding/following text as literal words, not a
     * directive boundary.
     */
    protected function registerMessageTemplates(): void
    {
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.invoice-issued',
            subjects: [
                'de' => 'Rechnung {{ $invoiceNumber }} von {{ $sellerName }}',
                'en' => 'Invoice {{ $invoiceNumber }} from {{ $sellerName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo {{ $recipientName }},</p>
                    <p>anbei bekommst du die Rechnung <strong>{{ $invoiceNumber }}</strong>
                    über <strong>{{ $totalGross }} {{ $currency }}</strong>.</p>
                    <p>Bitte begleiche den Betrag bis zum <strong>{{ $dueOn }}</strong>
                    unter Angabe der Rechnungsnummer.</p>
                    <p>Mit freundlichen Grüßen<br>{{ $sellerName }}</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Dear {{ $recipientName }},</p>
                    <p>please find attached invoice <strong>{{ $invoiceNumber }}</strong>
                    for <strong>{{ $totalGross }} {{ $currency }}</strong>.</p>
                    <p>Payment is due by <strong>{{ $dueOn }}</strong>, quoting the
                    invoice number.</p>
                    <p>Kind regards<br>{{ $sellerName }}</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'invoiceNumber' => 'RE-2026-0142',
                'totalGross' => '35.70',
                'currency' => 'EUR',
                'dueOn' => '28.08.2026',
                'sellerName' => 'Konventix Demo GmbH',
            ],
        ));

        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.invoice-paid',
            subjects: [
                'de' => 'Deine Rechnung {{ $invoiceNumber }} – bezahlt',
                'en' => 'Your invoice {{ $invoiceNumber }} – paid',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo {{ $recipientName }},</p>
                    <p>vielen Dank für deine Zahlung über <strong>{{ $totalGross }} {{ $currency }}</strong>
                    am <strong>{{ $paidAt }}</strong> via <strong>{{ $paidVia }}</strong>.</p>
                    <p>Anbei bekommst du die Rechnung <strong>{{ $invoiceNumber }}</strong> als Beleg.</p>
                    <p>Mit freundlichen Grüßen<br>{{ $sellerName }}</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Dear {{ $recipientName }},</p>
                    <p>thank you for your payment of <strong>{{ $totalGross }} {{ $currency }}</strong>
                    on <strong>{{ $paidAt }}</strong> via <strong>{{ $paidVia }}</strong>.</p>
                    <p>Please find attached invoice <strong>{{ $invoiceNumber }}</strong> as your receipt.</p>
                    <p>Kind regards<br>{{ $sellerName }}</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'invoiceNumber' => 'RE-2026-0142',
                'totalGross' => '35.70',
                'currency' => 'EUR',
                'paidAt' => '28.08.2026',
                'paidVia' => 'Kreditkarte',
                'sellerName' => 'Konventix Demo GmbH',
            ],
        ));

        // ADR-0048 point 2: a Gutschrift gets a document and a mail, like an
        // invoice. One template covers both reasons (refund/transfer) —
        // `reasonLabelDe`/`reasonLabelEn` carry both words already, so the
        // template body stays branch-free rather than gluing an
        // `@if($reasonCode === ...)` onto the strings this renders from
        // (`.ai/rules/app-modules-src.md`). The refund-specific sentence
        // about the original payment method is guarded on `invoiceNumber`'s
        // sibling condition instead: `SendCreditNoteMail` only ever sets
        // `reasonLabelDe`/`En` to the refund pair when the reason is a
        // refund, and the template checks that string, not a raw code.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.credit-note-issued',
            subjects: [
                'de' => 'Gutschrift {{ $creditNoteNumber }} von {{ $sellerName }}',
                'en' => 'Credit note {{ $creditNoteNumber }} from {{ $sellerName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo {{ $recipientName }},</p>
                    <p>anbei bekommst du die Gutschrift <strong>{{ $creditNoteNumber }}</strong>
                    über <strong>{{ $totalGross }} {{ $currency }}</strong> vom
                    <strong>{{ $issuedOn }}</strong>, Grund: <strong>{{ $reasonLabelDe }}</strong>.</p>
                    @if ($invoiceNumber)
                    <p>Die Gutschrift bezieht sich auf Rechnung <strong>{{ $invoiceNumber }}</strong>.</p>
                    @endif
                    @if ($reasonLabelDe === 'Erstattung')
                    <p>Der Betrag wird über den ursprünglichen Zahlungsweg erstattet; das
                    dauert je nach Anbieter einige Werktage.</p>
                    @endif
                    <p>Mit freundlichen Grüßen<br>{{ $sellerName }}</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Dear {{ $recipientName }},</p>
                    <p>please find attached credit note <strong>{{ $creditNoteNumber }}</strong>
                    for <strong>{{ $totalGross }} {{ $currency }}</strong> dated
                    <strong>{{ $issuedOn }}</strong>, reason: <strong>{{ $reasonLabelEn }}</strong>.</p>
                    @if ($invoiceNumber)
                    <p>This credit note refers to invoice <strong>{{ $invoiceNumber }}</strong>.</p>
                    @endif
                    @if ($reasonLabelEn === 'Refund')
                    <p>The amount will be refunded via the original payment method; this
                    takes a few business days depending on the provider.</p>
                    @endif
                    <p>Kind regards<br>{{ $sellerName }}</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'creditNoteNumber' => 'GS-2026-0007',
                'totalGross' => '35.70',
                'currency' => 'EUR',
                'issuedOn' => '28.08.2026',
                'reasonLabelDe' => 'Erstattung',
                'reasonLabelEn' => 'Refund',
                'invoiceNumber' => 'RE-2026-0142',
                'sellerName' => 'Konventix Demo GmbH',
            ],
        ));

        // ADR-0048 point 3: a cart checkout's own confirmation — Registration
        // already tells a direct order's registrant their submission went
        // through, so this template exists for `settlesType: 'cart'` only
        // (`SendOrderConfirmationOnOrderPlaced`).
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.order-confirmation',
            subjects: [
                'de' => 'Deine Bestellung {{ $orderNumberShort }}',
                'en' => 'Your order {{ $orderNumberShort }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>vielen Dank für deine Bestellung <strong>{{ $orderNumberShort }}</strong>
                    vom {{ $placedAt }}.</p>
                    <table>
                    <tbody>
                    @foreach ($lines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    <td>{{ $line['lineGross'] }} {{ $currency }}</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>
                    @if ($subtotalGross)
                    <p>Zwischensumme: {{ $subtotalGross }} {{ $currency }}</p>
                    @foreach ($coupons as $coupon)
                    <p>Rabatt ({{ $coupon['code'] }}): −{{ $coupon['discountGross'] }} {{ $currency }}</p>
                    @endforeach
                    @endif
                    <p>Gesamt: <strong>{{ $totalGross }} {{ $currency }}</strong></p>

                    BLADE.self::FULFILLMENT_MAIL_DE.<<<'BLADE'
                    @if ($reservationUntil)
                    <p>Deine Reservierung gilt bis {{ $reservationUntil }} — schließ die
                    Zahlung bis dahin ab.</p>
                    @endif
                    @if ($payUrl)
                    <p><a href="{{ $payUrl }}">Jetzt bezahlen</a></p>
                    @endif
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>thank you for your order <strong>{{ $orderNumberShort }}</strong>
                    placed on {{ $placedAt }}.</p>
                    <table>
                    <tbody>
                    @foreach ($lines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    <td>{{ $line['lineGross'] }} {{ $currency }}</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>
                    @if ($subtotalGross)
                    <p>Subtotal: {{ $subtotalGross }} {{ $currency }}</p>
                    @foreach ($coupons as $coupon)
                    <p>Discount ({{ $coupon['code'] }}): −{{ $coupon['discountGross'] }} {{ $currency }}</p>
                    @endforeach
                    @endif
                    <p>Total: <strong>{{ $totalGross }} {{ $currency }}</strong></p>

                    BLADE.self::FULFILLMENT_MAIL_EN.<<<'BLADE'
                    @if ($reservationUntil)
                    <p>Your reservation holds until {{ $reservationUntil }} — please
                    complete payment before then.</p>
                    @endif
                    @if ($payUrl)
                    <p><a href="{{ $payUrl }}">Pay now</a></p>
                    @endif
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'orderNumberShort' => 'A1B2C3',
                'placedAt' => '28.08.2026',
                'lines' => [
                    ['label' => 'Tagesticket', 'quantity' => 2, 'lineGross' => '30.00'],
                ],
                'currency' => 'EUR',
                'subtotalGross' => '30.00',
                'coupons' => [
                    ['code' => 'FRUEHBUCHER', 'discountGross' => '5.00'],
                ],
                'totalGross' => '25.00',
                'reservationUntil' => '28.08.2026 18:00',
                'ordersUrl' => 'https://example.test/my/orders',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'payUrl' => 'https://example.test/cart',
                'fulfillmentType' => 'pickup_at_event',
                'pickupPointName' => 'Infopoint',
                'pickupAddress' => null,
                'pickupCode' => 'K7QM-4XWD',
                'minimumAge' => 16,
            ],
        ));

        // ADR-0071 point 5, spec §5.1: how to pay by transfer — the text
        // block is the accessible form (ADR-0055 point 3), the PDF and the
        // GiroCode ride as attachments. Contractual: no topic, no opt-out.
        // `SendSettlementInstructions` sends it.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.order-confirmation-bank-transfer',
            subjects: [
                'de' => 'Deine Bestellung {{ $orderNumberShort }} – so bezahlst du per Überweisung',
                'en' => 'Your order {{ $orderNumberShort }} – how to pay by bank transfer',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>vielen Dank für deine Bestellung <strong>{{ $orderNumberShort }}</strong>.
                    Sie ist vorgemerkt. Bitte überweise den Betrag auf dieses Konto:</p>
                    <table>
                    <tbody>
                    <tr><td>Kontoinhaber</td><td><strong>{{ $accountHolder }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $iban }}</strong></td></tr>
                    @if ($bic)
                    <tr><td>BIC</td><td>{{ $bic }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankName }}</td></tr>
                    <tr><td>Betrag</td><td><strong>{{ $amount }} {{ $currency }}</strong></td></tr>
                    @if ($dueOn)
                    <tr><td>Zahlbar bis</td><td><strong>{{ $dueOn }}</strong></td></tr>
                    @endif
                    <tr><td>Verwendungszweck</td><td><strong>{{ $purpose }}</strong></td></tr>
                    </tbody>
                    </table>
                    <p>Gib bitte genau diesen Verwendungszweck an, damit wir deine Zahlung
                    zuordnen können.</p>
                    @if ($giroCodeAttached)
                    <p>Im Anhang findest du einen GiroCode (girocode.svg), den deine
                    Banking-App scannen kann.</p>
                    @endif
                    @if ($invoiceNumber)
                    <p>Deine Rechnung <strong>{{ $invoiceNumber }}</strong> liegt dieser Mail bei.</p>
                    @endif
                    @if ($fulfillmentType === 'none')
                    <p>Dein Ticket bekommst du, sobald die Überweisung bei uns eingegangen ist.</p>
                    @endif

                    BLADE.self::FULFILLMENT_MAIL_DE.<<<'BLADE'
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>thank you for your order <strong>{{ $orderNumberShort }}</strong>.
                    It is held for you. Please transfer the amount to this account:</p>
                    <table>
                    <tbody>
                    <tr><td>Account holder</td><td><strong>{{ $accountHolder }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $iban }}</strong></td></tr>
                    @if ($bic)
                    <tr><td>BIC</td><td>{{ $bic }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankName }}</td></tr>
                    <tr><td>Amount</td><td><strong>{{ $amount }} {{ $currency }}</strong></td></tr>
                    @if ($dueOn)
                    <tr><td>Pay by</td><td><strong>{{ $dueOn }}</strong></td></tr>
                    @endif
                    <tr><td>Payment reference</td><td><strong>{{ $purpose }}</strong></td></tr>
                    </tbody>
                    </table>
                    <p>Please quote exactly this payment reference so we can match your
                    payment.</p>
                    @if ($giroCodeAttached)
                    <p>The attached GiroCode (girocode.svg) can be scanned by your banking
                    app.</p>
                    @endif
                    @if ($invoiceNumber)
                    <p>Your invoice <strong>{{ $invoiceNumber }}</strong> is attached.</p>
                    @endif
                    @if ($fulfillmentType === 'none')
                    <p>Your ticket follows once the transfer has reached us.</p>
                    @endif

                    BLADE.self::FULFILLMENT_MAIL_EN.<<<'BLADE'
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'accountHolder' => 'SXLAN e.V.',
                'iban' => 'DE89 3704 0044 0532 0130 00',
                'bic' => 'COBADEFFXXX',
                'bankName' => 'Commerzbank',
                'amount' => '119.00',
                'currency' => 'EUR',
                'dueOn' => '08.10.2026',
                'purpose' => 'KVX-2026-00042',
                'invoiceNumber' => 'KVX-2026-00042',
                'giroCodeAttached' => true,
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
                'fulfillmentType' => 'none',
                'pickupPointName' => null,
                'pickupAddress' => null,
                'pickupCode' => null,
                'minimumAge' => null,
            ],
        ));

        // ADR-0071 point 7: the payment reminder, sent only when a person
        // clicks (#359's console) — the same block as the confirmation.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.payment-reminder',
            subjects: [
                'de' => 'Erinnerung: Zahlung zu Bestellung {{ $orderNumberShort }} noch offen',
                'en' => 'Reminder: payment for order {{ $orderNumberShort }} still open',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>zu deiner Bestellung <strong>{{ $orderNumberShort }}</strong> haben wir noch
                    keinen Zahlungseingang gefunden. Falls du schon überwiesen hast, kannst du
                    diese Mail ignorieren. Sonst überweise den Betrag bitte auf dieses Konto:</p>
                    <table>
                    <tbody>
                    <tr><td>Kontoinhaber</td><td><strong>{{ $accountHolder }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $iban }}</strong></td></tr>
                    @if ($bic)
                    <tr><td>BIC</td><td>{{ $bic }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankName }}</td></tr>
                    <tr><td>Betrag</td><td><strong>{{ $amount }} {{ $currency }}</strong></td></tr>
                    @if ($dueOn)
                    <tr><td>Zahlbar bis</td><td><strong>{{ $dueOn }}</strong></td></tr>
                    @endif
                    <tr><td>Verwendungszweck</td><td><strong>{{ $purpose }}</strong></td></tr>
                    </tbody>
                    </table>
                    @if ($invoiceNumber)
                    <p>Deine Rechnung <strong>{{ $invoiceNumber }}</strong> liegt noch einmal bei.</p>
                    @endif
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>we have not yet received the payment for your order
                    <strong>{{ $orderNumberShort }}</strong>. If you have already transferred it,
                    please ignore this mail. Otherwise please transfer the amount to this account:</p>
                    <table>
                    <tbody>
                    <tr><td>Account holder</td><td><strong>{{ $accountHolder }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $iban }}</strong></td></tr>
                    @if ($bic)
                    <tr><td>BIC</td><td>{{ $bic }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankName }}</td></tr>
                    <tr><td>Amount</td><td><strong>{{ $amount }} {{ $currency }}</strong></td></tr>
                    @if ($dueOn)
                    <tr><td>Pay by</td><td><strong>{{ $dueOn }}</strong></td></tr>
                    @endif
                    <tr><td>Payment reference</td><td><strong>{{ $purpose }}</strong></td></tr>
                    </tbody>
                    </table>
                    @if ($invoiceNumber)
                    <p>Your invoice <strong>{{ $invoiceNumber }}</strong> is attached again.</p>
                    @endif
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'accountHolder' => 'SXLAN e.V.',
                'iban' => 'DE89 3704 0044 0532 0130 00',
                'bic' => null,
                'bankName' => 'Commerzbank',
                'amount' => '119.00',
                'currency' => 'EUR',
                'dueOn' => '08.10.2026',
                'purpose' => 'KVX-2026-00042',
                'invoiceNumber' => null,
                'giroCodeAttached' => true,
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
            ],
        ));

        // Spec §5.2: pay at the entrance — the amount and the reference to
        // give at the desk. No ticket and no invoice exist yet, and the
        // template names neither. Contractual, no topic.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.order-confirmation-on-site',
            subjects: [
                'de' => 'Deine Bestellung {{ $orderNumberShort }} – Zahlung am Eingang',
                'en' => 'Your order {{ $orderNumberShort }} – pay at the entrance',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>vielen Dank für deine Bestellung <strong>{{ $orderNumberShort }}</strong>.
                    Sie ist vorgemerkt; du bezahlst am Eingang
                    <strong>{{ $amount }} {{ $currency }}</strong>.</p>
                    <p>Nenn an der Kasse deine Bestellnummer <strong>{{ $reference }}</strong>.</p>
                    @if ($instructions)
                    <p>{{ $instructions }}</p>
                    @endif
                    <p>Dein Ticket bekommst du, sobald du am Eingang bezahlt hast.</p>
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>thank you for your order <strong>{{ $orderNumberShort }}</strong>.
                    It is held for you; you pay <strong>{{ $amount }} {{ $currency }}</strong>
                    at the entrance.</p>
                    <p>Give your order number <strong>{{ $reference }}</strong> at the desk.</p>
                    @if ($instructions)
                    <p>{{ $instructions }}</p>
                    @endif
                    <p>Your ticket is issued once you have paid at the entrance.</p>
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'amount' => '119.00',
                'currency' => 'EUR',
                'reference' => 'A1B2C3D4',
                'instructions' => 'Kasse im Foyer, ab 16 Uhr.',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
            ],
        ));

        // Spec §5.1, ruling A1: an open invoice the payer already holds,
        // now paid — by transfer, or by card or at the door after a switch
        // (`SendPaymentReceivedMailOnOrderPaid`). Contractual, no topic.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.payment-received',
            subjects: [
                'de' => 'Zahlung zu Bestellung {{ $orderNumberShort }} eingegangen',
                'en' => 'Payment for order {{ $orderNumberShort }} received',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>deine Zahlung über <strong>{{ $amount }} {{ $currency }}</strong> zur
                    Bestellung <strong>{{ $orderNumberShort }}</strong> ist am
                    <strong>{{ $receivedOn }}</strong> bei uns eingegangen
                    ({{ $paidVia }}). Vielen Dank!</p>
                    @if ($invoiceNumber)
                    <p>Deine Rechnung <strong>{{ $invoiceNumber }}</strong> ist damit bezahlt.</p>
                    @endif
                    <p>Enthält deine Bestellung ein Ticket, bekommst du es gleich in einer
                    eigenen Mail.</p>

                    BLADE.self::FULFILLMENT_MAIL_DE.<<<'BLADE'
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>your payment of <strong>{{ $amount }} {{ $currency }}</strong> for order
                    <strong>{{ $orderNumberShort }}</strong> reached us on
                    <strong>{{ $receivedOn }}</strong> ({{ $paidVia }}). Thank you!</p>
                    @if ($invoiceNumber)
                    <p>Your invoice <strong>{{ $invoiceNumber }}</strong> is now paid.</p>
                    @endif
                    <p>If your order includes a ticket, it follows in a separate mail.</p>

                    BLADE.self::FULFILLMENT_MAIL_EN.<<<'BLADE'
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'amount' => '119.00',
                'currency' => 'EUR',
                'receivedOn' => '02.10.2026',
                'paidVia' => 'Überweisung (Vorkasse)',
                'invoiceNumber' => 'KVX-2026-00042',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
                'fulfillmentType' => 'pickup_at_event',
                'pickupPointName' => 'Infopoint',
                'pickupAddress' => null,
                'pickupCode' => 'K7QM-4XWD',
                'minimumAge' => null,
            ],
        ));

        // F5c (D-COM-22, ADR-0087 point 5): the mail a pickup order's payer gets
        // the moment the order is paid — whichever way it was paid, which the
        // other payment mails do not all cover (a card payment gets the
        // invoice mail only) — with the code in the text and its QR attached
        // (`SendPickupCodeMailOnOrderPaid`). The block in the middle is the
        // one every pickup mail shares. Contractual: it carries what the guest
        // needs to collect what they paid for, so no topic and no opt-out.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.pickup-code',
            subjects: [
                'de' => 'Dein Abholcode zu Bestellung {{ $orderNumberShort }}',
                'en' => 'Your pickup code for order {{ $orderNumberShort }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>deine Bestellung <strong>{{ $orderNumberShort }}</strong> ist bezahlt. Hier
                    steht, wie du sie abholst.</p>
                    @if ($eventName)
                    <p>Veranstaltung: <strong>{{ $eventName }}</strong>
                    @if ($eventStartsAt)
                    ({{ $eventStartsAt }})
                    @endif
                    </p>
                    @endif
                    <table>
                    <tbody>
                    @foreach ($lines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>

                    BLADE.self::FULFILLMENT_MAIL_DE.<<<'BLADE'
                    @if ($qrContentId)
                    <p><img src="cid:{{ $qrContentId }}" alt="QR-Code zum Abholcode {{ $pickupCode }}" width="200" height="200"></p>
                    @endif
                    <p>Den QR-Code findest du auch auf der Bestellseite.</p>
                    <p><a href="{{ $orderUrl }}">Bestellung mit QR-Code ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>your order <strong>{{ $orderNumberShort }}</strong> is paid. Here is how you
                    collect it.</p>
                    @if ($eventName)
                    <p>Event: <strong>{{ $eventName }}</strong>
                    @if ($eventStartsAt)
                    ({{ $eventStartsAt }})
                    @endif
                    </p>
                    @endif
                    <table>
                    <tbody>
                    @foreach ($lines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>

                    BLADE.self::FULFILLMENT_MAIL_EN.<<<'BLADE'
                    @if ($qrContentId)
                    <p><img src="cid:{{ $qrContentId }}" alt="QR code for pickup code {{ $pickupCode }}" width="200" height="200"></p>
                    @endif
                    <p>You will also find the QR code on the order page.</p>
                    <p><a href="{{ $orderUrl }}">View order with QR code</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'fulfillmentType' => 'pickup_at_event',
                'pickupPointName' => 'Infopoint',
                'pickupAddress' => null,
                'pickupCode' => 'K7QM-4XWD',
                'minimumAge' => 16,
                'lines' => [
                    ['label' => 'Club-Mate 0,5 l', 'quantity' => 6],
                ],
                'eventName' => 'SX31',
                'eventStartsAt' => '20.11.2026 16:00 CET',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
                // A preview cannot resolve `cid:`.
                'qrContentId' => null,
            ],
        ));

        // F5c (D-COM-32): the morning before the event, to everybody who
        // still has goods to collect (`RemindPickupOrders`). Transactional,
        // like the mail above: it repeats the code and the forfeit note of an
        // order somebody paid for, so it carries no topic and no opt-out.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.pickup-reminder',
            subjects: [
                'de' => 'Erinnerung: Deine Bestellung {{ $orderNumberShort }} wartet auf dich',
                'en' => 'Reminder: your order {{ $orderNumberShort }} is waiting for you',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    @if ($eventName)
                    <p>morgen ist <strong>{{ $eventName }}</strong>
                    @if ($eventStartsAt)
                    (Beginn: {{ $eventStartsAt }})
                    @endif
                    — und deine Vorbestellung <strong>{{ $orderNumberShort }}</strong> wartet auf die
                    Abholung.</p>
                    @else
                    <p>morgen ist die Veranstaltung — und deine Vorbestellung
                    <strong>{{ $orderNumberShort }}</strong> wartet auf die Abholung.</p>
                    @endif
                    <p>Das ist noch abzuholen:</p>
                    <table>
                    <tbody>
                    @foreach ($openLines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>

                    BLADE.self::FULFILLMENT_MAIL_DE.<<<'BLADE'
                    @if ($qrContentId)
                    <p><img src="cid:{{ $qrContentId }}" alt="QR-Code zum Abholcode {{ $pickupCode }}" width="200" height="200"></p>
                    @endif
                    <p>Den QR-Code findest du auch auf der Bestellseite.</p>
                    <p><a href="{{ $orderUrl }}">Bestellung mit QR-Code ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    @if ($eventName)
                    <p><strong>{{ $eventName }}</strong> is tomorrow
                    @if ($eventStartsAt)
                    (starts {{ $eventStartsAt }})
                    @endif
                    — and your pre-order <strong>{{ $orderNumberShort }}</strong> is waiting to be
                    collected.</p>
                    @else
                    <p>The event is tomorrow — and your pre-order
                    <strong>{{ $orderNumberShort }}</strong> is waiting to be collected.</p>
                    @endif
                    <p>Still to collect:</p>
                    <table>
                    <tbody>
                    @foreach ($openLines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>

                    BLADE.self::FULFILLMENT_MAIL_EN.<<<'BLADE'
                    @if ($qrContentId)
                    <p><img src="cid:{{ $qrContentId }}" alt="QR code for pickup code {{ $pickupCode }}" width="200" height="200"></p>
                    @endif
                    <p>You will also find the QR code on the order page.</p>
                    <p><a href="{{ $orderUrl }}">View order with QR code</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'fulfillmentType' => 'pickup_at_event',
                'pickupPointName' => 'Infopoint',
                'pickupAddress' => null,
                'pickupCode' => 'K7QM-4XWD',
                'minimumAge' => 16,
                'openLines' => [
                    ['label' => 'Club-Mate 0,5 l', 'quantity' => 4],
                ],
                'eventName' => 'SX31',
                'eventStartsAt' => '20.11.2026 16:00 CET',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
                // A preview cannot resolve `cid:`.
                'qrContentId' => null,
            ],
        ));

        // ADR-0048 point 3: a failed attempt explained to the payer, with a
        // link back to wherever they can try again
        // (`SendPaymentFailedMailOnPaymentFailed`).
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.payment-failed',
            subjects: [
                'de' => 'Zahlung zu Bestellung {{ $orderNumberShort }} fehlgeschlagen',
                'en' => 'Payment for order {{ $orderNumberShort }} failed',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>deine Zahlung zur Bestellung <strong>{{ $orderNumberShort }}</strong>
                    ist fehlgeschlagen. {{ $reason }}</p>
                    @if ($payBy)
                    <p>Bitte schließ die Zahlung bis {{ $payBy }} ab — danach wird die
                    Bestellung storniert und das Reservierte wieder freigegeben.</p>
                    @endif
                    <p><a href="{{ $retryUrl }}">Zahlung erneut versuchen</a></p>
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>your payment for order <strong>{{ $orderNumberShort }}</strong>
                    failed. {{ $reason }}</p>
                    @if ($payBy)
                    <p>Please complete the payment by {{ $payBy }} — after that the order is
                    cancelled and what it held goes back on sale.</p>
                    @endif
                    <p><a href="{{ $retryUrl }}">Try payment again</a></p>
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3',
                'reason' => 'Die Karte wurde abgelehnt.',
                'retryUrl' => 'https://example.test/pay/A1B2C3',
                'ordersUrl' => 'https://example.test/my/orders',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'payBy' => '08.09.2026 18:00',
            ],
        ));

        // ADR-0057 point 8: money that had settled left again, explained to
        // the payer with the deadline of point 4 and the link back to paying
        // (`SendPaymentReversedMailOnPaymentReversed`). `reasonDe`/`reasonEn`
        // arrive as finished sentences, so this template never branches on
        // the reason — the raw bank or network code never reaches the payer, because
        // "the mail informs, it does not accuse".
        // The bank details appear when the brand offers transfer (ADR-0071
        // point 6, #188). That is the one `@if ($bankTransfer)` branch here
        // and in `commerce.payment-reversed-manual`: whether a brand offers
        // transfer is a fact of the brand, not a second kind of reversal, so
        // it does not earn a key variant of its own (two keys would become
        // four). The reference is the order reference, never the paid
        // invoice of the payment that left (`openInvoiceOf()`).
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.payment-reversed',
            subjects: [
                'de' => 'Zahlung zu Bestellung {{ $orderNumberShort }} wurde zurückgebucht',
                'en' => 'Payment for order {{ $orderNumberShort }} was reversed',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>der Betrag von <strong>{{ $amount }} {{ $currency }}</strong> zur
                    Bestellung <strong>{{ $orderNumberShort }}</strong> wurde zurückgebucht.
                    {{ $reasonDe }}</p>
                    <p>Deine Bestellung bleibt bestehen. Bitte gleich den Betrag bis zum
                    <strong>{{ $dueOn }}</strong> aus.</p>
                    <p><a href="{{ $payUrl }}">Jetzt bezahlen</a></p>
                    @if ($bankTransfer)
                    <p>Du kannst den Betrag auch überweisen:</p>
                    <table>
                    <tbody>
                    <tr><td>Kontoinhaber</td><td><strong>{{ $bankTransfer['accountHolder'] }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $bankTransfer['ibanGrouped'] }}</strong></td></tr>
                    @if ($bankTransfer['bic'])
                    <tr><td>BIC</td><td>{{ $bankTransfer['bic'] }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankTransfer['bankName'] }}</td></tr>
                    <tr><td>Betrag</td><td><strong>{{ $bankTransfer['amount'] }} {{ $bankTransfer['currency'] }}</strong></td></tr>
                    <tr><td>Verwendungszweck</td><td><strong>{{ $bankTransfer['purpose'] }}</strong></td></tr>
                    </tbody>
                    </table>
                    @endif
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>the amount of <strong>{{ $amount }} {{ $currency }}</strong> for order
                    <strong>{{ $orderNumberShort }}</strong> was reversed. {{ $reasonEn }}</p>
                    <p>Your order stands. Please settle the amount by
                    <strong>{{ $dueOn }}</strong>.</p>
                    <p><a href="{{ $payUrl }}">Pay now</a></p>
                    @if ($bankTransfer)
                    <p>You can also pay the amount by bank transfer:</p>
                    <table>
                    <tbody>
                    <tr><td>Account holder</td><td><strong>{{ $bankTransfer['accountHolder'] }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $bankTransfer['ibanGrouped'] }}</strong></td></tr>
                    @if ($bankTransfer['bic'])
                    <tr><td>BIC</td><td>{{ $bankTransfer['bic'] }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankTransfer['bankName'] }}</td></tr>
                    <tr><td>Amount</td><td><strong>{{ $bankTransfer['amount'] }} {{ $bankTransfer['currency'] }}</strong></td></tr>
                    <tr><td>Payment reference</td><td><strong>{{ $bankTransfer['purpose'] }}</strong></td></tr>
                    </tbody>
                    </table>
                    @endif
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'amount' => '119.00',
                'currency' => 'EUR',
                'reasonDe' => 'Die Bank meldet, dass das Konto zum Zeitpunkt der Abbuchung nicht ausreichend gedeckt war.',
                'reasonEn' => 'The bank reports that the account did not have sufficient funds at the time of the debit.',
                'dueOn' => '14.09.2026',
                'payUrl' => 'https://example.test/pay/A1B2C3D4',
                'ordersUrl' => 'https://example.test/my/orders',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'bankTransfer' => [
                    'accountHolder' => 'SXLAN e.V.',
                    'iban' => 'DE89370400440532013000',
                    'ibanGrouped' => 'DE89 3704 0044 0532 0130 00',
                    'bic' => 'COBADEFFXXX',
                    'bankName' => 'Commerzbank',
                    'amount' => '119.00',
                    'currency' => 'EUR',
                    'dueOn' => null,
                    'purpose' => 'A1B2C3D4',
                    'purposeIsInvoiceNumber' => false,
                ],
            ],
        ));

        // The same fact for an order that cannot be repaid online: a cart
        // order, because `CheckoutController` is addressed by registration
        // ULID and repaying a reversed cart is a follow-up. Its own key
        // rather than an `@if ($payUrl)` branch — keeping the templates
        // free of branches keeps a per-brand `TemplateOverride` simple too
        // (`.ai/rules/app-modules-src.md`), the same split
        // `commerce.invoice-issued`/`commerce.invoice-paid` draws. The one
        // exception is the `@if ($bankTransfer)` block above (#188).
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.payment-reversed-manual',
            subjects: [
                'de' => 'Zahlung zu Bestellung {{ $orderNumberShort }} wurde zurückgebucht',
                'en' => 'Payment for order {{ $orderNumberShort }} was reversed',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>der Betrag von <strong>{{ $amount }} {{ $currency }}</strong> zur
                    Bestellung <strong>{{ $orderNumberShort }}</strong> wurde zurückgebucht.
                    {{ $reasonDe }}</p>
                    <p>Deine Bestellung bleibt bestehen; der Betrag ist bis zum
                    <strong>{{ $dueOn }}</strong> erneut offen. Eine Online-Zahlung ist für
                    diese Bestellung derzeit nicht möglich — der Veranstalter kann eine
                    Überweisung oder eine Zahlung vor Ort verbuchen.</p>
                    @if ($bankTransfer)
                    <p>Du kannst den Betrag auch überweisen:</p>
                    <table>
                    <tbody>
                    <tr><td>Kontoinhaber</td><td><strong>{{ $bankTransfer['accountHolder'] }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $bankTransfer['ibanGrouped'] }}</strong></td></tr>
                    @if ($bankTransfer['bic'])
                    <tr><td>BIC</td><td>{{ $bankTransfer['bic'] }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankTransfer['bankName'] }}</td></tr>
                    <tr><td>Betrag</td><td><strong>{{ $bankTransfer['amount'] }} {{ $bankTransfer['currency'] }}</strong></td></tr>
                    <tr><td>Verwendungszweck</td><td><strong>{{ $bankTransfer['purpose'] }}</strong></td></tr>
                    </tbody>
                    </table>
                    @endif
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>the amount of <strong>{{ $amount }} {{ $currency }}</strong> for order
                    <strong>{{ $orderNumberShort }}</strong> was reversed. {{ $reasonEn }}</p>
                    <p>Your order stands; the amount is owed again by
                    <strong>{{ $dueOn }}</strong>. Paying online is not available for this
                    order at the moment — the organizer can book a bank transfer or a
                    payment at the door.</p>
                    @if ($bankTransfer)
                    <p>You can also pay the amount by bank transfer:</p>
                    <table>
                    <tbody>
                    <tr><td>Account holder</td><td><strong>{{ $bankTransfer['accountHolder'] }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $bankTransfer['ibanGrouped'] }}</strong></td></tr>
                    @if ($bankTransfer['bic'])
                    <tr><td>BIC</td><td>{{ $bankTransfer['bic'] }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankTransfer['bankName'] }}</td></tr>
                    <tr><td>Amount</td><td><strong>{{ $bankTransfer['amount'] }} {{ $bankTransfer['currency'] }}</strong></td></tr>
                    <tr><td>Payment reference</td><td><strong>{{ $bankTransfer['purpose'] }}</strong></td></tr>
                    </tbody>
                    </table>
                    @endif
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'amount' => '119.00',
                'currency' => 'EUR',
                'reasonDe' => 'Die Bank meldet, dass das Konto zum Zeitpunkt der Abbuchung nicht ausreichend gedeckt war.',
                'reasonEn' => 'The bank reports that the account did not have sufficient funds at the time of the debit.',
                'dueOn' => '14.09.2026',
                'ordersUrl' => 'https://example.test/my/orders',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'bankTransfer' => [
                    'accountHolder' => 'SXLAN e.V.',
                    'iban' => 'DE89370400440532013000',
                    'ibanGrouped' => 'DE89 3704 0044 0532 0130 00',
                    'bic' => 'COBADEFFXXX',
                    'bankName' => 'Commerzbank',
                    'amount' => '119.00',
                    'currency' => 'EUR',
                    'dueOn' => null,
                    'purpose' => 'A1B2C3D4',
                    'purposeIsInvoiceNumber' => false,
                ],
            ],
        ));

        // ADR-0048 point 3: one template for every shop-operator notice on
        // the `commerce.operations` topic — `title`/`detail`/`url` are
        // already composed where the notice is raised
        // (`NotifyOperatorsOnStockExhausted`, `NotifyOperatorsOnPaymentFailed`,
        // `NotifyOperatorsOnPaymentReversalRecorded`,
        // `NotifyOperatorsOnPaymentUnapplied`, and `ReconcilePayments`), so
        // this stays branch-free regardless of `kind` — ADR-0057 point 8's
        // new kinds needed no template change at all. Since 0.37.0 the chains
        // send it (`Notices\OperationsNotices`, D-NTF-09), and Messaging adds
        // the acknowledgement link to the mail (D-NTF-04).
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.operations-notice',
            subjects: [
                'de' => '{{ $title }}',
                'en' => '{{ $title }}',
            ],
            bodies: [
                'de' => '<p>{{ $detail }}</p><p><a href="{{ $url }}">In der Konsole öffnen</a></p>',
                'en' => '<p>{{ $detail }}</p><p><a href="{{ $url }}">Open in the console</a></p>',
            ],
            defaultLocale: 'en',
            sample: [
                'title' => 'Lager leer: Tagesticket',
                'detail' => 'Das Kontingent für Tagesticket ist ausverkauft.',
                'url' => 'https://example.test/admin/products',
            ],
        ));

        // D-NTF-08 (#649 AP5): the 08:00 summary of abandoned checkouts
        // (`Notices\AbandonedCheckoutSummary`), to stage 1 of the
        // `commerce.checkout-abandoned` chain, only on a day there were any.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: AbandonedCheckoutSummary::TEMPLATE,
            subjects: [
                'de' => 'Abgebrochene Checkouts: {{ $count }} seit der letzten Zusammenfassung',
                'en' => 'Abandoned checkouts: {{ $count }} since the last summary',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>seit der letzten Zusammenfassung wurden {{ $count }} Checkouts abgebrochen, zusammen {{ $totalDe }}. Niemand wurde dazu einzeln benachrichtigt.</p>
                    @if ($repeatedBuyers)
                    <p>Diese Käufer haben mehrfach abgebrochen und seitdem nichts gekauft:</p>
                    <ul>
                    @foreach ($repeatedBuyers as $buyer)
                        <li>{{ $buyer['name'] ?? 'Unbekannter Käufer' }}: {{ $buyer['checkouts'] }} abgebrochene Checkouts, {{ $buyer['attempts'] }} Zahlversuche</li>
                    @endforeach
                    </ul>
                    @else
                    <p>Niemand hat mehrfach abgebrochen, ohne danach zu kaufen.</p>
                    @endif
                    <p><a href="{{ $url }}">Abgebrochene Checkouts in der Konsole ansehen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>since the last summary {{ $count }} checkouts were abandoned, worth {{ $totalEn }} together. Nobody was notified about them one by one.</p>
                    @if ($repeatedBuyers)
                    <p>These buyers abandoned repeatedly and have bought nothing since:</p>
                    <ul>
                    @foreach ($repeatedBuyers as $buyer)
                        <li>{{ $buyer['name'] ?? 'Unknown buyer' }}: {{ $buyer['checkouts'] }} abandoned checkouts, {{ $buyer['attempts'] }} payment attempts</li>
                    @endforeach
                    </ul>
                    @else
                    <p>Nobody abandoned repeatedly without buying afterwards.</p>
                    @endif
                    <p><a href="{{ $url }}">See the abandoned checkouts in the console</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'count' => 4,
                'totalDe' => '476,00 €',
                'totalEn' => '€476.00',
                'repeatedBuyers' => [
                    ['name' => 'Erika Mustermann', 'checkouts' => 2, 'attempts' => 5],
                ],
                'url' => 'https://example.test/admin/orders?view=abandoned',
            ],
        ));

        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'commerce.coupon-issued',
            subjects: [
                'de' => 'Dein Rabattcode: {{ $couponName }}',
                'en' => 'Your coupon code: {{ $couponName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>für dich gibt es einen persönlichen Rabatt: <strong>{{ $couponName }}</strong> – {{ __($summary, $summaryValues) }}.</p>
                    <p>Dein Code: <strong>{{ $code }}</strong></p>
                    @isset($validUntil)
                    <p>Er gilt bis zum {{ $validUntil }}.</p>
                    @endisset
                    <p>Löse ihn im Warenkorb ein. Er ist an dein Konto gebunden und funktioniert nur für dich.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Deine Rabatte ansehen</a></p>
                    @endisset
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hi {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>here is a personal discount for you: <strong>{{ $couponName }}</strong> – {{ __($summary, $summaryValues) }}.</p>
                    <p>Your code: <strong>{{ $code }}</strong></p>
                    @isset($validUntil)
                    <p>It is valid until {{ $validUntil }}.</p>
                    @endisset
                    <p>Apply it in your cart. It is bound to your account and works only for you.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">See your coupons</a></p>
                    @endisset
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika',
                'couponName' => 'Summer LAN regulars',
                'summary' => ':percent % off',
                'summaryValues' => ['percent' => '15'],
                'code' => 'K7M2QX9TPA',
                'validUntil' => '31.12.2026',
                'url' => 'https://lan.example.test/my/coupons',
            ],
        ));
    }

    /**
     * ADR-0048 point 3: the shop operators' own topic — a sold-out variant
     * or a failed payment, in-app and by mail, both suppressible (an
     * operator may prefer just one channel) and digestable, declared here
     * for future non-urgent operational sends on it. Every notice on it is
     * sent by Messaging's chains since 0.37.0 (D-NTF-09), which send each
     * stage `urgent` (D-ESC-07) — the night pause already decided when — the
     * same `HoldPolicy`/D-CNT-08 reasoning an urgent announcement uses.
     *
     * An operator-audience topic (bugfix round 2026-09-21, Task 9): its
     * in-app rows show in the console bell on the admin host, never in the
     * participant inbox of an organizer who is also a registrant, and the
     * preferences page offers it only to accounts that reach the console.
     */
    protected function registerMessageTopics(): void
    {
        $this->app->make(TopicRegistry::class)->register(new Topic(
            key: 'commerce.operations',
            label: 'Shop operations',
            defaultChannels: [Channel::InApp, Channel::Mail],
            suppressible: true,
            digestable: true,
            audience: TopicAudience::Operator,
        ));

        // Coupons spec §10 (#440): a personal code was issued to you. Push
        // is offered and off until the person turns it on — a discount is
        // never urgent — and the topic is suppressible: the footer of every
        // mail links to `/settings/notifications` (R1). Not digestable: the
        // code is the content.
        $this->app->make(TopicRegistry::class)->register(new Topic(
            key: 'commerce.coupons',
            label: 'My coupons',
            defaultChannels: [Channel::InApp, Channel::Mail],
            suppressible: true,
            digestable: false,
            optInChannels: [Channel::Push],
        ));
    }

    /**
     * D-NTF-09 (#649 AP5, ADR-0095): every Commerce operations notice is a
     * notice type on Messaging's chains — one per `OperationsNoticeKind`,
     * keyed `commerce.<kind>`, on the `commerce.operations` topic and its one
     * template — so nothing in Commerce pages the role holders itself any
     * more. Without an operator's own chain the default of D-NTF-06 applies
     * (`OperationsNotices::defaultChain()`); `commerce.checkout-abandoned`
     * defaults to the 08:00 summary (D-NTF-08) and builds it itself.
     *
     * The three subject kinds share one `NoticeSubject`: who may see
     * Commerce's operations on a brand does not depend on the row.
     */
    protected function registerNoticeTypes(): void
    {
        $types = $this->app->make(NoticeTypeRegistry::class);

        foreach ([OperationsNotices::SUBJECT_ORDER, OperationsNotices::SUBJECT_PAYMENT, OperationsNotices::SUBJECT_VARIANT] as $subjectType) {
            $types->registerSubject($subjectType, CommerceNoticeSubject::class);
        }

        foreach (OperationsNoticeKind::cases() as $kind) {
            $summarised = $kind === OperationsNoticeKind::CheckoutAbandoned;

            $types->register(new NoticeType(
                key: $kind->noticeTypeKey(),
                label: $kind->label(),
                topicKey: OperationsNotices::TOPIC,
                templateKey: OperationsNotices::TEMPLATE,
                subjectType: $kind->subjectType(),
                defaultDelivery: $summarised ? NoticeDelivery::DailySummary : NoticeDelivery::Chain,
                defaultChain: OperationsNotices::defaultChain(),
                summary: $summarised ? AbandonedCheckoutSummary::class : null,
            ));
        }
    }

    /**
     * What a registration cost and whether it is settled, contributed to
     * Registration's own account page.
     *
     * Asked about one registration whose ownership the caller has already
     * established, Commerce answers completely; the standalone list lives at
     * `/my/orders` and reads `payer_user_id` (ADR-0044).
     *
     * `static` because SlotRegistry is a singleton that outlives the request
     * under Octane, and a closure capturing `$this` would pin this provider
     * in memory with it.
     */
    protected function registerSlots(): void
    {
        // The Event dashboard's money card (#92): fetches its own numbers from
        // `CommerceStatsController` and renders nothing without `ViewOrders`.
        $this->app->make(SlotRegistry::class)->add(
            slot: 'event.admin.dashboard',
            module: 'commerce',
            component: 'commerce/EventRevenueCard',
            props: [],
            order: 30,
        );

        $this->app->make(SlotRegistry::class)->add(
            slot: 'registration.mine.show',
            module: 'commerce',
            component: 'commerce/RegistrationSettlement',
            props: static function (array $context): array {
                // ADR-0036 made "one order per registration" false; the one
                // that matters to the payer is the newest.
                $order = Order::query()
                    ->where('settles_type', 'registration')
                    ->where('settles_id', $context['registrationId'])
                    // Same order as `CheckoutController::orderFor()`, id
                    // tiebreak included (nit 41): the page and the slot must
                    // never disagree about which order is the payable one.
                    ->latest('created_at')
                    ->orderByDesc('id')
                    ->first();

                // A registration paid through the cart has an order that
                // settles the *cart* (`settles_type = cart`), so the lookup
                // above misses it (#288). Once that order has moved past
                // pending/cancelled it is the registration's settlement and
                // renders through the same mapping as a direct one.
                $cartOf = null;

                if ($order === null) {
                    // Resolved once: the line, its cart and the cart's order
                    // feed both the settled-order check and the cart card.
                    $cartOf = self::cartOfRegistration($context['registrationId']);
                    $order = self::settledOrderOf($cartOf);
                }

                if ($order === null) {
                    // No order is no longer the same as nothing to pay:
                    // an `instant` settlement is a cart line instead
                    // (ADR-0080, #210). Free
                    // settlement creates neither, and both null is then the
                    // correct and common answer (ADR-0026).
                    return [
                        'settlement' => null,
                        'cart' => self::cartSettlementFor($cartOf)?->toArray(),
                    ];
                }

                $invoice = Invoice::query()
                    ->where('order_id', $order->getKey())
                    ->latest('issued_on')
                    ->first();

                return [
                    // An order settles this registration: that is the
                    // payable thing, and any cart line it came from has
                    // already been checked out.
                    'cart' => null,
                    // The pay link is `Settlement\PayLink`'s to decide, not
                    // this slot's (GitLab #197): an inline `Pending` check
                    // here hid it on a `payment_reversed` order the ADR-0057
                    // point 3 rule makes payable again everywhere else.
                    'settlement' => RegistrationSettlementData::ofOrder(
                        $order,
                        $invoice,
                        documentUrl: $invoice?->document_path === null ? null : URL::temporarySignedRoute(
                            'commerce.my.invoice.document',
                            now()->addMinutes(30),
                            ['invoice' => $invoice->getKey()],
                            absolute: false,
                        ),
                    )->toArray(),
                ];
            },
            order: 10,
        );

        // The shop's contribution to Event's `event.landing` slot (ADR-0047,
        // Task 8): what a visitor can buy for this edition, resolved
        // server-side the same way Registration's `EventOffers` is, so the
        // call to action is in the first paint rather than a fetch behind
        // it. `static` for the reason above — this registry outlives the
        // request under Octane. Renders nothing when the brand has no
        // products for this event, exactly like `EventOffers` does for no
        // public types.
        $this->app->make(SlotRegistry::class)->add(
            slot: 'event.landing',
            module: 'commerce',
            component: 'commerce/ShopLandingCard',
            props: static function (array $context): array {
                // Cached in the brand's `shop` scope for thirty seconds: the
                // sold-out flag is volatile, so a sale never bumps and the
                // short TTL carries it; product and variant writes bump
                // `shop` (`InvalidateShopCatalogue`). Nothing in it depends
                // on the viewer.
                return app(BrandCache::class)->rememberIn(
                    (string) app(BrandContext::class)->id(),
                    'shop',
                    'landing-card:'.$context['eventId'],
                    static function () use ($context): array {
                        $products = Product::query()
                            ->published()
                            ->where('event_id', $context['eventId'])
                            ->with(['variants', 'category'])
                            ->orderBy('name')
                            ->get();

                        $media = app(MediaLibrary::class);
                        $imageUrls = $media->urlsFor(array_values(array_map(strval(...), $products->pluck('image_media_id')->filter()->unique()->all())), absolute: false);
                        $taxCalculator = app(TaxCalculator::class);

                        // The PAngV end price is the server's to compute (#3), and
                        // the §19 election that decides it belongs to the brand's
                        // operator. Resolved once off the first product rather than
                        // per product: every row here is this brand's.
                        $first = $products->first();
                        $smallBusinessScheme = $first === null
                            ? false
                            : app(OperatorSettings::class)->sellerForBrand($first->brand_id)->smallBusinessScheme;

                        // F5b (D-COM-25): the event's pickup point, for the
                        // goods collected there — one read, only when any is.
                        $pickupPoint = $first === null || ! $products->contains(static fn (Product $product): bool => $product->fulfillment_type->needsEvent())
                            ? null
                            : app(PickupPoints::class)->forEvent($first->brand_id, $context['eventId']);

                        return [
                            // Whether the amounts below carry any VAT at all
                            // (branch review NEW-4) now travels on each priced
                            // product, as the treatment the calculation resolved
                            // (`ShopProductData::$smallBusinessScheme`, #244) — the
                            // election below only feeds that calculation, so the
                            // card and `/shop` cannot label the same product
                            // differently.
                            //
                            // In which currency (#234): the brand's own, read
                            // off the same row, so no public card hardcodes a
                            // symbol. Empty where there is nothing to price — the
                            // card renders nothing at all then.
                            'currency' => $first === null
                                ? ''
                                : app(OperatorSettings::class)->currencyForBrand($first->brand_id),
                            'products' => $products
                                ->map(fn (Product $product): array => ShopProductData::ofModel(
                                    $product,
                                    $product->image_media_id === null ? null : ($imageUrls[$product->image_media_id] ?? null),
                                    $taxCalculator,
                                    $smallBusinessScheme,
                                    $pickupPoint,
                                )->toArray())
                                ->all(),
                        ];
                    },
                    30,
                );
            },
            order: 20,
        );

        // Coupons spec §6: the code field and "Available for you" on an
        // invoice-settled type's registration form. `static` for the reason
        // above; the props class is resolved per render.
        $this->app->make(SlotRegistry::class)->add(
            slot: 'registration.coupons',
            module: 'commerce',
            component: 'commerce/RegistrationCouponCodes',
            props: static fn (array $context): array => app(RegistrationCouponOffer::class)->propsFor($context),
            order: 10,
        );
    }

    /**
     * The cart's answer to "where is this registration paid" (#210).
     *
     * `CreateOrderOnSettlementRequested` routes every `instant` settlement
     * into the registrant's cart instead of placing an order (ADR-0080). Until this existed the slot read
     * "no order" as "nothing to show", so a registration with a live cart
     * line rendered an empty page while its twenty-minute hold ran out —
     * exactly what the operator hit on dev.
     *
     * The newest line wins for the same reason the newest order does
     * (ADR-0036): a re-priced amendment adds a second one, and the payable
     * one is the last. Brand scoping is `BelongsToBrand`'s global scope —
     * this slot only ever renders on a brand host.
     *
     * `static`, called from the static slot closure that outlives this
     * provider under Octane; `OperatorSettings` is resolved at call time
     * rather than captured, for the same reason.
     *
     * @param  array{line: CartLine, cart: Cart, order: ?Order}|null  $cartOf
     */
    private static function cartSettlementFor(?array $cartOf): ?RegistrationCartSettlementData
    {
        if ($cartOf === null) {
            return null;
        }

        ['line' => $line, 'cart' => $cart, 'order' => $order] = $cartOf;

        $settings = app(OperatorSettings::class);

        return RegistrationCartSettlementData::ofCart(
            $cart,
            $settings->currencyForBrand($line->brand_id),
            self::grossOfLine($line, $settings),
            $order?->status,
        );
    }

    /**
     * The cart's order when it is past "checkout started" and not dead:
     * paid, reversed, refunded and the like, which the registration page
     * must show as a settlement rather than as a started checkout (#288).
     *
     * @param  array{line: CartLine, cart: Cart, order: ?Order}|null  $cartOf
     */
    private static function settledOrderOf(?array $cartOf): ?Order
    {
        $order = $cartOf['order'] ?? null;

        return $order !== null && $order->status !== OrderStatus::Pending && ! $order->status->isCalledOff()
            ? $order
            : null;
    }

    private static function checkedOutOrderOf(Cart $cart): ?Order
    {
        if ($cart->status !== CartStatus::CheckedOut || $cart->checked_out_order_id === null) {
            return null;
        }

        return Order::query()->whereKey($cart->checked_out_order_id)->first();
    }

    /**
     * A registration's newest cart line, its cart and the order that cart
     * became (if any), looked up once.
     *
     * @return array{line: CartLine, cart: Cart, order: ?Order}|null
     */
    private static function cartOfRegistration(string $registrationId): ?array
    {
        $line = CartLine::query()
            ->where('kind', CartLineKind::Registration)
            ->where('ref_id', $registrationId)
            ->latest('created_at')
            ->first();

        $cart = $line === null ? null : Cart::query()->whereKey($line->cart_id)->first();

        return $line === null || $cart === null
            ? null
            : ['line' => $line, 'cart' => $cart, 'order' => self::checkedOutOrderOf($cart)];
    }

    /**
     * What the line costs the payer, gross (ADR-0030) — the same
     * `TaxCalculator` call `CartController::show()` makes for the whole
     * cart, on this one line, so the amount here and the amount one click
     * away are computed the same way rather than nearly the same way.
     *
     * No billing party (`billingVatId`/`billingCountryCode` both null) for
     * the reason `PlaceOrderFromCart` gives: a cart has no invoice
     * recipient, so this always resolves ADR-0030's domestic-standard
     * treatment or the operator's own §19 election — never reverse charge.
     */
    private static function grossOfLine(CartLine $line, OperatorSettings $settings): string
    {
        return app(TaxCalculator::class)->calculate(
            lines: [[
                'label' => $line->label,
                'quantity' => $line->quantity,
                'unit_amount_net' => $line->unit_amount_net,
                'tax_class' => $line->tax_class->value,
            ]],
            operatorSmallBusinessScheme: $settings->sellerForBrand($line->brand_id)->smallBusinessScheme,
            billingVatId: null,
            billingCountryCode: null,
        )->totalGross;
    }

    /**
     * Orders, invoice numbers, products, categories, coupons and coupon codes
     * in the console search (#677, ADR-0099), each read through the Query of
     * its own list.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new OrderSearchSource);
        $registry->add(new InvoiceSearchSource);
        $registry->add(new ProductSearchSource);
        $registry->add(new ProductCategorySearchSource);
        $registry->add(new CouponSearchSource);
        $registry->add(new CouponCodeSearchSource);
    }

    protected function registerNavigation(): void
    {
        $registry = $this->app->make(NavigationRegistry::class);

        // The brand topbar's own entry (ADR-0047, ADR-0080 point 4): no
        // permission — anyone browsing the brand's own domain may shop,
        // signed in or not — and shown once the brand has a published
        // product, so a brand that sells only registrations shows no empty
        // shop. The page itself answers on every brand.
        $registry->add(
            new NavigationItem(
                module: 'commerce',
                label: 'Shop',
                url: '/shop',
                icon: 'shopping-bag',
                order: 30,
                area: NavigationItem::AREA_BRAND,
                visible: static function (): bool {
                    $brandId = app(BrandContext::class)->id();

                    return $brandId !== null && app(ShopCatalogue::class)->hasPublishedProducts($brandId);
                },
            ),
        );

        // The cart (ADR-0047 Task 11, ADR-0080 point 4) — right after
        // "Shop", shown once the signed-in person's cart holds live lines:
        // `CartSummary`'s count, which `HandleInertiaRequests` also shares
        // as the badge.
        $registry->add(
            new NavigationItem(
                module: 'commerce',
                label: 'Cart',
                url: '/cart',
                icon: 'shopping-cart',
                order: 31,
                area: NavigationItem::AREA_BRAND,
                visible: static fn (): bool => app(CartSummary::class)->countFor(request()) > 0,
            ),
        );

        $registry->add(
            new NavigationItem(
                module: 'commerce',
                label: 'Products',
                url: '/admin/products',
                icon: 'package',
                order: 24,
                query: ProductsQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'i',
            ),
        );

        // F5a (D-COM-33): the shop's categories, beside the products and
        // under the same capability; equal `order` keeps registration order.
        $registry->add(
            new NavigationItem(
                module: 'commerce',
                label: 'Product categories',
                url: '/admin/product-categories',
                icon: 'layers',
                order: 24,
                query: ProductCategoriesQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );

        $registry->add(
            new NavigationItem(
                module: 'commerce',
                label: 'Orders',
                url: '/admin/orders',
                icon: 'receipt',
                order: 25,
                query: OrdersQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'o',
            ),
        );

        $registry->add(
            new NavigationItem(
                module: 'commerce',
                label: 'Settlement',
                url: '/admin/settlement-accounts',
                icon: 'landmark',
                order: 26,
                query: SettlementAccountsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );

        $registry->add(
            new NavigationItem(
                module: 'commerce',
                label: 'Bookkeeping',
                url: '/admin/bookkeeping',
                icon: 'book-open-check',
                order: 27,
                query: BookkeepingSettingsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );

        $registry->add(
            new NavigationItem(
                module: 'commerce',
                label: 'Coupons',
                url: '/admin/coupons',
                icon: 'ticket-percent',
                order: 28,
                query: CouponsQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'k',
            ),
        );

        // The account menu (ADR-0044). No `permission`, and none is missing:
        // the menu renders only for a signed-in user and the controller
        // authorizes on ownership, which is not a capability anybody holds.
        $registry->add(
            new NavigationItem(
                module: 'commerce',
                label: 'My orders',
                url: '/my/orders',
                icon: 'receipt',
                order: 20,
                area: NavigationItem::AREA_ACCOUNT,
            ),
        );

        // #440: My account → Coupons, beside My orders and for the same
        // reason without a permission: the Query authorizes on ownership.
        // Shown to every signed-in member; the page says so when they hold none.
        $registry->add(
            new NavigationItem(
                module: 'commerce',
                label: 'My coupons',
                url: '/my/coupons',
                icon: 'badge-percent',
                order: 21,
                area: NavigationItem::AREA_ACCOUNT,
            ),
        );
    }

    /**
     * The `settlement_provider` kind of Platform's target registry
     * (ADR-0066 §7.3, D-CPL-11), so a console picker can offer "Stripe"
     * rather than `stripe` without anybody reading this module's tables
     * (ADR-0004). The provider is built through the container because it
     * takes the adapter registry, which is itself a boot-time singleton.
     */
    protected function registerTargetProviders(): void
    {
        $this->app->make(TargetDirectory::class)->register(
            $this->app->make(SettlementProviderTargetProvider::class),
        );

        // Coupons spec §9: products and variants as coupon targets.
        $this->app->make(TargetDirectory::class)->register(new ProductTargetProvider);
    }

    /**
     * D-MCP-05 (ADR-0096): this module's `/v1` endpoints as MCP tools. Each line
     * is a decision about one endpoint — its name, and whether calling it is
     * destructive or idempotent (the hints a client shows its user).
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_coupons', 'commerce', 'api.v1.coupons.index', 'List coupons'),
            new McpToolSpec('create_coupon', 'commerce', 'api.v1.coupons.store', 'Create a coupon'),
            new McpToolSpec('update_coupon', 'commerce', 'api.v1.coupons.update', 'Update a coupon', null, true, true),
            new McpToolSpec('add_coupon_codes', 'commerce', 'api.v1.coupons.codes.store', 'Add coupon codes'),
            new McpToolSpec('disable_coupon', 'commerce', 'api.v1.coupons.disable', 'Disable a coupon', null, true, true),
            new McpToolSpec('list_coupon_redemptions', 'commerce', 'api.v1.coupons.redemptions.index', 'List coupon redemptions'),
            new McpToolSpec('list_imported_orders', 'commerce', 'api.v1.imports.orders.index', 'List imported orders', personalData: true),
            new McpToolSpec('get_coupon', 'commerce', 'api.v1.coupons.show', 'Show a coupon'),
            new McpToolSpec('enable_coupon', 'commerce', 'api.v1.coupons.enable', 'Switch a coupon back on', null, false, true),
            new McpToolSpec('archive_coupon', 'commerce', 'api.v1.coupons.archive', 'Archive a coupon', 'Takes it out of the index and switches it off; codes and uses stay.', true, true),
            new McpToolSpec('list_coupon_codes', 'commerce', 'api.v1.coupons.codes.index', 'List the codes of a coupon', personalData: true),
            new McpToolSpec('disable_coupon_code', 'commerce', 'api.v1.coupons.codes.disable', 'Switch one coupon code off', null, true, true),
            new McpToolSpec('list_products', 'commerce', 'api.v1.products.index', 'List shop products'),
            new McpToolSpec('get_product', 'commerce', 'api.v1.products.show', 'Show a product with its variants'),
            new McpToolSpec('list_product_variants', 'commerce', 'api.v1.products.variants.index', 'List the variants of a product'),
            new McpToolSpec('create_product', 'commerce', 'api.v1.products.store', 'Create a product with its variants'),
            new McpToolSpec('update_product', 'commerce', 'api.v1.products.update', 'Replace a product and its variants', 'Send every field and the whole variant list; a variant left out is deleted.', true, true),
            new McpToolSpec('delete_product', 'commerce', 'api.v1.products.destroy', 'Delete a product no order refers to', null, true, true),
            new McpToolSpec('list_product_categories', 'commerce', 'api.v1.product-categories.index', 'List shop categories'),
            new McpToolSpec('get_product_category', 'commerce', 'api.v1.product-categories.show', 'Show a shop category'),
            new McpToolSpec('create_product_category', 'commerce', 'api.v1.product-categories.store', 'Create a shop category'),
            new McpToolSpec('update_product_category', 'commerce', 'api.v1.product-categories.update', 'Replace a shop category', null, true, true),
            new McpToolSpec('delete_product_category', 'commerce', 'api.v1.product-categories.destroy', 'Delete a shop category that holds no products', null, true, true),
            new McpToolSpec('list_orders', 'commerce', 'api.v1.orders.index', 'List orders', personalData: true),
            new McpToolSpec('get_order', 'commerce', 'api.v1.orders.show', 'Show an order with lines, payments and credit notes', personalData: true),
            new McpToolSpec('list_overdue_orders', 'commerce', 'api.v1.orders.overdue', 'List bank-transfer orders past their due day', personalData: true),
            new McpToolSpec('list_settlement_accounts', 'commerce', 'api.v1.settlement-accounts.index', 'List the brand\'s settlement accounts', 'Provider and label only; no bank details.'),
            new McpToolSpec('get_commerce_settings', 'commerce', 'api.v1.commerce-settings.show', 'Show the brand\'s Commerce settings'),
            new McpToolSpec('get_waiting_room_settings', 'commerce', 'api.v1.waiting-room-settings.show', 'Show the brand\'s waiting-room settings'),
            new McpToolSpec('get_commerce_event_stats', 'commerce', 'api.v1.events.commerce-stats', 'Money numbers of an event'),
            new McpToolSpec('get_bookkeeping_settings', 'commerce', 'api.v1.bookkeeping.settings.show', 'Show the bookkeeping export settings'),
        );

        $tools->exempt('api.v1.orders.refund', 'Sends money back to a payer: API only, within the token\'s money limit; a model moves no money.');
        $tools->exempt('api.v1.orders.book-payment', 'Marks an order paid and counts its gross against the token\'s money limit: API only, a model books no money.');
        $tools->exempt('api.v1.orders.cancel-unpaid', 'Gives up an order and voids its invoice: API only.');
        $tools->exempt('api.v1.orders.return-stock', 'Puts a cancelled order\'s stock back: API only, order writes are not tools.');
        $tools->exempt('api.v1.orders.remind', 'Mails the payer: API only, a model sends no mail to a person.');
        $tools->exempt('api.v1.orders.extend-deadline', 'Moves what a payer owes by when: API only, order writes are not tools.');
        $tools->exempt('api.v1.orders.billing-address', 'Completes the billing party and may issue an invoice: API only.');
        $tools->exempt('api.v1.commerce-settings.update', 'Settings writes are API only.');
        $tools->exempt('api.v1.waiting-room-settings.update', 'Settings writes are API only.');
        $tools->exempt('api.v1.bookkeeping.settings.update', 'Settings writes are API only.');
        $tools->exempt('api.v1.coupons.redemptions.give-back', 'Gives a spent coupon use back: it changes what a buyer may claim, API only.');
        $tools->exempt('api.v1.invoices.document', 'A PDF of the archive that names the buyer: a download, no use for a model.');
        $tools->exempt('api.v1.credit-notes.document', 'A PDF of the archive that names the buyer: a download, no use for a model.');
        $tools->exempt('api.v1.bookkeeping.datev', 'The financial export of the whole operator, a file for the tax advisor.');
        $tools->exempt('api.v1.bookkeeping.journal', 'The financial export of the whole operator, a file for the tax advisor.');

        // D-V1-14 (#744): the order import settles orders as paid elsewhere, which is money.
        $tools->exempt('api.v1.imports.orders.store', 'The order import books purchases as paid without a payment provider: money is API only, by decision (#744).');
    }
}
