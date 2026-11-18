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
use Konventix\Commerce\Mail\CommerceMessageTemplates;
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
use Konventix\Commerce\Search\OrderFootprintSource;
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
use Konventix\Platform\Users\AccountFootprints;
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
     * The mail wording lives in `Mail\CommerceMessageTemplates` (#722).
     */
    protected function registerMessageTemplates(): void
    {
        CommerceMessageTemplates::register($this->app->make(TemplateRegistry::class));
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

    /**
     * The account page's counted line for this module (#800).
     */
    protected function registerAccountFootprints(AccountFootprints $registry): void
    {
        $registry->add(new OrderFootprintSource);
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
