<?php

declare(strict_types=1);

namespace Konventix\Platform\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Ssr\HttpGateway;
use Inertia\Ssr\SsrRenderFailed;
use Konventix\Admission\Events\ParticipantAdmissionReplaced;
use Konventix\Admission\Events\ParticipantAdmitted;
use Konventix\Admission\Events\ParticipantHubAccessEnded;
use Konventix\Admission\Events\ParticipantPresenceChanged;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Event\Events\EventHubLayoutChanged;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Actions\UpdateBrandAnalytics;
use Konventix\Platform\Analytics\AnalyticsSettings;
use Konventix\Platform\Audience\EventAudience;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\Types\CardsBlock;
use Konventix\Platform\Blocks\Types\HeroBlock;
use Konventix\Platform\Blocks\Types\InstanceVersionBlock;
use Konventix\Platform\Blocks\Types\SocialLinksBlock;
use Konventix\Platform\Blocks\Types\TextBlock;
use Konventix\Platform\Branding\BrandIdentityResolver;
use Konventix\Platform\Brands\ApplicationBrandTimezones;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Brands\PropagatesBrandContextToQueue;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Caching\CachedRows;
use Konventix\Platform\Caching\InvalidateBrandCache;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Console\Commands\PruneUnattachedUploadsCommand;
use Konventix\Platform\Cookies\CookieDeclaration;
use Konventix\Platform\Cookies\CookiePreferences;
use Konventix\Platform\Cookies\CookieRegistry;
use Konventix\Platform\Dashboard\AttentionRegistry;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Dashboard\NoEventTimeline;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Platform\Enums\CookieCategory;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Environment\DeploymentEnvironment;
use Konventix\Platform\Environment\InstanceVersion;
use Konventix\Platform\Events\ReportFiled;
use Konventix\Platform\Events\ReportResolved;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Features\BrandFeatureRegistry;
use Konventix\Platform\Features\BrandSettingsCard;
use Konventix\Platform\Features\BrandSettingsCardRegistry;
use Konventix\Platform\Frontend\BoundedSsrGateway;
use Konventix\Platform\Frontend\MemoizedVite;
use Konventix\Platform\Fulfillment\PickupHandover;
use Konventix\Platform\Gdpr\HubAccessGdprHandler;
use Konventix\Platform\Http\Controllers\CaddyAskController;
use Konventix\Platform\Http\Controllers\MediaFileController;
use Konventix\Platform\Http\Controllers\ThemeFontFileController;
use Konventix\Platform\Http\Controllers\ThemeStylesheetController;
use Konventix\Platform\Http\Middleware\EnsureActiveEvent;
use Konventix\Platform\Http\Middleware\EnsureBrandContext;
use Konventix\Platform\Http\Middleware\EnsureFeatureIsActive;
use Konventix\Platform\Http\Middleware\EnsureModuleIsActive;
use Konventix\Platform\Http\Middleware\EnsureWaitingRoomAdmission;
use Konventix\Platform\Http\Middleware\ServeGuestPageCache;
use Konventix\Platform\Hub\ActiveEventContext;
use Konventix\Platform\Hub\HubCatalogue;
use Konventix\Platform\Hub\HubLayoutResolver;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Imports\ImportContext;
use Konventix\Platform\Interactions\StaticPageSubjectType;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Legal\NoPublicLegalTexts;
use Konventix\Platform\Legal\NoSignupLegalTexts;
use Konventix\Platform\Legal\PublicLegalTexts;
use Konventix\Platform\Legal\SignupLegalTexts;
use Konventix\Platform\Listeners\GuardNonProductionMail;
use Konventix\Platform\Listeners\Metrics\RecordInteractionMetrics;
use Konventix\Platform\Listeners\MovePlatformDataOnAccountsMerged;
use Konventix\Platform\Listeners\ProjectHubAccess;
use Konventix\Platform\Listeners\ProjectHubLayout;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Locales\VariantAwareLoader;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Metrics\PlatformMetrics;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandDomain;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Modules\BrandFeatures;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Modules\RequestBrandLookup;
use Konventix\Platform\Money\MoneyLimit;
use Konventix\Platform\Money\RefusesTokenMoney;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Operators\BrandOperatorPreferences;
use Konventix\Platform\Operators\ConsoleEntryLink;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleModuleActivation;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Pages\PageAccess;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Pricing\CouponQuote;
use Konventix\Platform\Pricing\EndPriceCalculator;
use Konventix\Platform\Pricing\NoCouponQuote;
use Konventix\Platform\Pricing\NoEndPrices;
use Konventix\Platform\Pricing\NoPaymentMethodCatalogue;
use Konventix\Platform\Pricing\PaymentMethodCatalogue;
use Konventix\Platform\Queries\BrandMenuQuery;
use Konventix\Platform\Queries\BrandsQuery;
use Konventix\Platform\Queries\CatalogueThemesQuery;
use Konventix\Platform\Queries\FooterLinksQuery;
use Konventix\Platform\Queries\MediaItemsQuery;
use Konventix\Platform\Queries\ModerationCommentsQuery;
use Konventix\Platform\Queries\OperatorQuery;
use Konventix\Platform\Queries\RolesQuery;
use Konventix\Platform\Queries\StaticPagesAdminQuery;
use Konventix\Platform\Queries\StorageBrandsQuery;
use Konventix\Platform\Queries\ThemeFontsQuery;
use Konventix\Platform\Realtime\BrandApplicationProvider;
use Konventix\Platform\Realtime\OperatorReverbApp;
use Konventix\Platform\Reconciliation\Checks\AdmissionWithoutPaidOrder;
use Konventix\Platform\Reconciliation\Checks\CheckInReadModelContradictsAdmission;
use Konventix\Platform\Reconciliation\Checks\ConfirmedRegistrationWithoutAdmission;
use Konventix\Platform\Reconciliation\Checks\PaidOrderWithoutConfirmedRegistration;
use Konventix\Platform\Reconciliation\DriftCheck;
use Konventix\Platform\Reconciliation\DriftSource;
use Konventix\Platform\Reconciliation\DriftSources;
use Konventix\Platform\Reconciliation\Reconciler;
use Konventix\Platform\Rooms\NoRoomActivity;
use Konventix\Platform\Rooms\RoomActivity;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use Konventix\Platform\Sales\EventCapacity;
use Konventix\Platform\Sales\EventTicketTypes;
use Konventix\Platform\Sales\NoEventCapacity;
use Konventix\Platform\Sales\NoEventTicketTypes;
use Konventix\Platform\Sales\NoPublicTicketOffers;
use Konventix\Platform\Sales\PublicTicketOffers;
use Konventix\Platform\Search\MediaSearchSource;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Search\StaticPageSearchSource;
use Konventix\Platform\Seating\NoRowSeating;
use Konventix\Platform\Seating\NoSeatCategories;
use Konventix\Platform\Seating\NoSeatUnitLedger;
use Konventix\Platform\Seating\RowSeating;
use Konventix\Platform\Seating\SeatCategories;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Platform\Sponsors\NoSponsorDisplay;
use Konventix\Platform\Sponsors\SponsorDisplay;
use Konventix\Platform\Sponsors\SponsorUsage;
use Konventix\Platform\Storage\DiskResolver;
use Konventix\Platform\Storage\MediaOrigins;
use Konventix\Platform\Storage\MediaStorageMigration;
use Konventix\Platform\Storage\StorageMigrationRegistry;
use Konventix\Platform\Storage\ThemeFontStorageMigration;
use Konventix\Platform\Targets\TargetDirectory;
use Konventix\Platform\Theming\ThemeSelectionResolver;
use Konventix\Platform\Users\AccountFootprints;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Pennant\Events\AllFeaturesPurged;
use Laravel\Pennant\Events\FeatureDeleted;
use Laravel\Pennant\Events\FeaturesPurged;
use Laravel\Pennant\Events\FeatureUpdated;
use Laravel\Pennant\Events\FeatureUpdatedForAllScopes;
use Laravel\Pennant\Feature;
use Laravel\Reverb\ApplicationManager;
use Laravel\Telescope\Telescope;

/**
 * Kernel module. Owns brand resolution and scoping, the module gate, and the
 * navigation and UI slot registries — the machinery every other module
 * registers itself against (ADR-0003).
 *
 * This is the one provider allowed to know about cross-cutting mechanism. It
 * still knows nothing about any specific module: the gate discovers modules
 * from the registry, and modules push their own navigation and slots in.
 */
class PlatformServiceProvider extends ModuleServiceProvider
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
        return 'platform';
    }

    /**
     * The one cross-module default (ADR-0045): everything in the catalogue,
     * for the person who runs the brand. Platform owns the catalogue, so this
     * names no other module's enum.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::everything('platform.brand-admin', 'Brand Admin'),
            // D-INT-08: the person who works the moderation queue, and nothing else.
            DefaultRole::of('platform.moderator', 'Moderator', Permission::ModerateInteractions),
        ];
    }

    public function boot(): void
    {
        parent::boot();

        $this->registerRouteMiddleware();
        $this->registerCaddyAskRoute();
        $this->registerMediaFileRoute();
        $this->registerThemeAssetRoutes();
        $this->registerMetrics();
        $this->registerOperatorBroadcasting();
        $this->registerSsrGateway();
        $this->configureRateLimiting();
        // ImportClock restores its own state; this is the net under it for a
        // worker whose request died mid-import (Octane keeps the process).
        if (class_exists(RequestTerminated::class)) {
            Event::listen(RequestTerminated::class, fn () => Carbon::setTestNow());
        }
        $this->app->make(PropagatesBrandContextToQueue::class)->register();
    }

    /**
     * Inertia's SSR gateway, bounded in time (#653, ADR-0049 §6): a missing or
     * stuck SSR process costs a visitor `inertia.ssr.timeout` seconds at most,
     * not Laravel's 30. Bound in `boot()`, after Inertia's own provider has
     * registered `HttpGateway` (`Gateway` and the `Inertia::ssr*` helpers both
     * resolve it by that name). A render that fails or times out is logged as a
     * warning, one line per page, so a log alert can watch the ssr role.
     */
    private function registerSsrGateway(): void
    {
        $this->app->singleton(HttpGateway::class, BoundedSsrGateway::class);

        Event::listen(SsrRenderFailed::class, function (SsrRenderFailed $failed): void {
            Log::warning('inertia.ssr.render_failed', [
                'component' => $failed->page['component'] ?? null,
                'type' => $failed->type->value,
                'error' => $failed->error,
            ]);
        });
    }

    /**
     * Protected uploads nobody attached live `platform.media.unattached_upload_days`
     * (#426). Daily and off-peak: the sweep is a few indexed reads when
     * nothing is due, and a day's lag on a seven-day grace period costs
     * nothing. `withoutOverlapping` like the other sweeps: a
     * run behind a backlog must not stack a second pass over the same rows.
     */
    protected function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneUnattachedUploadsCommand::class)->dailyAt('03:40')->withoutOverlapping(60);
        });
    }

    /**
     * The operator console's Reverb application as its own broadcast
     * connection (#374, D-RVB-01): the `reverb` connection's settings with
     * the operator credentials. Set once at boot, before `routes/channels.php`
     * (a `booted` callback) registers the board channel on it, and never
     * changed afterwards: Octane hands every request a copy of this config,
     * and the driver built from it is never swapped the way `BrandBroadcasting`
     * swaps the brand one. No APP_KEY, no connection (OperatorReverbApp).
     *
     * Beware: `Broadcast::purge('reverb-operator')` or `forgetDrivers()` drops
     * the board channel registration `routes/channels.php` put on the built
     * driver (the #346 trap); the channels are not re-registered afterwards.
     */
    private function registerOperatorBroadcasting(): void
    {
        $config = $this->app->make('config');
        $operatorApp = OperatorReverbApp::fromConfig($config);

        if ($operatorApp === null) {
            return;
        }

        $config->set('broadcasting.connections.'.OperatorReverbApp::CONNECTION, [
            ...(array) $config->get('broadcasting.connections.reverb', []),
            'driver' => 'reverb',
            'key' => $operatorApp->key,
            'secret' => $operatorApp->secret,
            'app_id' => $operatorApp->id,
        ]);
    }

    /**
     * The roles page's account type-ahead (#377): one bucket per console
     * user, sized for a person typing behind a 250 ms debounce, not a script
     * walking the alphabet.
     */
    private function configureRateLimiting(): void
    {
        // The console search (#677, D-SRC-03): per person. The palette searches as
        // you type after a 300 ms pause, so a minute allows a long session of it.
        RateLimiter::for('platform-search', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('platform-search:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        RateLimiter::for('platform-user-search', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('platform-user-search:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        // The guest page cache's session primer (0.24.0 §4b): a visitor
        // needs one session per brand, and each call writes a session row.
        // Per IP and generous, because an event's whole LAN may share one
        // address; a script minting sessions is what it bounds.
        RateLimiter::for('platform-session-start', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('platform-session-start:'.($request->ip() ?? 'unknown')));

        // The ALTCHA challenge endpoint (#770): no session, so per address of
        // origin. A solve takes seconds and a form asks for one challenge, so a
        // generous number still stops a script from farming signed nonces.
        RateLimiter::for('altcha-challenge', fn (Request $request): Limit => Limit::perMinute((int) config('altcha.challenges_per_minute'))
            ->by('altcha-challenge:'.($request->ip() ?? 'unknown')));

        // The Plausible event relay (#90): per address, and sized for a LAN
        // party behind one NAT, where every page view and every goal is an
        // event from the same address.
        RateLimiter::for('analytics-relay', fn (Request $request): Limit => Limit::perMinute(600)
            ->by('analytics-relay:'.($request->ip() ?? 'unknown')));

        // Spec §3: per user, every interactions write route is behind `auth`.
        RateLimiter::for('interactions-comment', fn (Request $request): Limit => Limit::perMinute(10)
            ->by('interactions-comment:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('interactions-react', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('interactions-react:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('interactions-report', fn (Request $request): Limit => Limit::perHour(10)
            ->by('interactions-report:'.$request->user()?->getAuthIdentifier()));
    }

    /**
     * Platform's own catalogue entries (ADR-0059) — the live hub's view
     * counter (D-HUB-04). Registered the way every module registers its
     * metrics, so that the kernel module is no exception to the rule it
     * holds the others to.
     */
    private function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...PlatformMetrics::definitions());
    }

    /**
     * Registered here rather than in routes/web/ because it must escape the
     * `web` group: Caddy asks about hosts that resolve to no brand yet, so
     * ResolveBrand would 404 every ask (see CaddyAskController).
     */
    private function registerCaddyAskRoute(): void
    {
        $this->app->make(Router::class)
            ->get('/caddy/ask', CaddyAskController::class)
            ->name('platform.caddy-ask');
    }

    /**
     * Media served through the application (ADR-0043) — for disks that are
     * not `public_direct`. Registered here rather than in `routes/web/` so it
     * escapes the `web` group: the operator console renders the same URLs on
     * the admin host, where ResolveBrand would 404 them (ADR-0029), and
     * public media needs neither a session nor a brand.
     */
    private function registerMediaFileRoute(): void
    {
        $this->app->make(Router::class)
            ->get('/media/{media}/{variant?}', MediaFileController::class)
            ->where(['media' => '[0-9A-Za-z]{26}', 'variant' => '[a-z0-9_-]+'])
            ->name('platform.media.show');
    }

    /**
     * Theme stylesheets and theme fonts (ADR-0074). Outside the `web` group
     * for the media route's reasons: no session, no brand resolution, and
     * the same root-relative URL answers on every brand host and on the
     * admin host, where the theme editor previews them.
     */
    private function registerThemeAssetRoutes(): void
    {
        $router = $this->app->make(Router::class);

        $router->get('/theme-assets/css/{theme}/{hash}.css', ThemeStylesheetController::class)
            ->where(['theme' => '[0-9A-Za-z]{26}', 'hash' => '[0-9a-z]{16}'])
            ->name('platform.themes.stylesheet');

        $router->get('/theme-assets/fonts/{font}/{hash}.woff2', ThemeFontFileController::class)
            ->where(['font' => '[0-9A-Za-z]{26}', 'hash' => '[0-9a-z]{16}'])
            ->name('platform.theme-fonts.file');
    }

    public function register(): void
    {
        parent::register();

        // ADR-0068 §8: variant catalogs overlay their base. `extend` applies
        // whether the loader is resolved yet or not.
        $this->app->extend(
            'translation.loader',
            fn (Loader $loader, Application $app): Loader => new VariantAwareLoader($loader, $app->make(Locales::class)),
        );

        // The reverb server resolves its applications from brand rows
        // (ADR-0025). Registered as a driver so REVERB_APP_PROVIDER selects
        // it; tests and single-app setups can keep the config driver.
        $this->callAfterResolving(
            ApplicationManager::class,
            fn (ApplicationManager $manager) => $manager->extend(
                'brands',
                fn (): BrandApplicationProvider => new BrandApplicationProvider,
            ),
        );
    }

    protected function registerBindings(): void
    {
        // 0.24.2: the root view's `@vite` tags are rendered once per worker
        // and entrypoint list, not on every request. The Blade directive and
        // the facade both resolve `Illuminate\Foundation\Vite`.
        $this->app->singleton(Vite::class, MemoizedVite::class);

        // Scoped, not singleton: these hold request-derived state, and under
        // Octane a singleton would leak one request's context into the next
        // request served by the same long-lived worker.
        $this->app->singleton(ExternalReferences::class);

        $this->app->scoped(ActorContext::class);
        $this->app->scoped(DryRunContext::class);
        $this->app->scoped(ActingClient::class);

        // #743: closed unless Extensibility provides the real per-token limit (`bindIf` so either load order works).
        $this->app->bindIf(MoneyLimit::class, RefusesTokenMoney::class);

        // 0.24.0 §4a: per-brand request data in the cache store. Stateless;
        // scoped all the same, so nothing it ever holds can outlive a request.
        $this->app->scoped(BrandCache::class);
        $this->app->scoped(RequestMemo::class);
        $this->app->scoped(CachedRows::class);
        $this->app->scoped(BrandOperatorPreferences::class);

        // #285: one merge's collector. Scoped, so a merge never reads the
        // lines of an earlier request in the same Octane worker.
        $this->app->scoped(AccountMergeReport::class);

        $this->app->scoped(ImportContext::class);
        $this->app->scoped(BrandContext::class);
        $this->app->scoped(OperatorContext::class);
        $this->app->scoped(ConsoleScope::class);
        // #791: the brand site's "Konsole" menu entry, memoised per request.
        $this->app->scoped(ConsoleEntryLink::class);
        $this->app->scoped(ConsoleModuleActivation::class);

        // Scoped for the same reason: it memoises which running event the
        // signed-in member is admitted to (design §5.1), an answer that
        // belongs to one request's user and brand and to no other.
        $this->app->scoped(ActiveEventContext::class);

        // D-AUD-01: contributors are tagged by Registration, Admission and Staffing;
        // none bound answers "nobody" (fail closed). Scoped: the memo is per request.
        $this->app->scoped(EventAudience::class, fn (Application $app): EventAudience => new EventAudience($app->tagged(EventAudience::TAG)));

        // D-PLT-23, ADR-0085: "holds a valid ticket" — Admission tags the one
        // contributor; none tagged answers false/null (fail closed).
        // #172: the read-model reconciliation. Each module tags its own
        // `DriftSource`; the checks compare their answers and write nothing.
        $this->app->tag([
            PaidOrderWithoutConfirmedRegistration::class,
            ConfirmedRegistrationWithoutAdmission::class,
            AdmissionWithoutPaidOrder::class,
            CheckInReadModelContradictsAdmission::class,
        ], DriftCheck::TAG);
        $this->app->singleton(DriftSources::class, fn (Application $app): DriftSources => new DriftSources($app->tagged(DriftSource::TAG)));
        $this->app->singleton(Reconciler::class, fn (Application $app): Reconciler => new Reconciler($app->tagged(DriftCheck::TAG), $app->make(DriftSources::class)));

        $this->app->scoped(TicketHolding::class, fn (Application $app): TicketHolding => new TicketHolding($app->tagged(TicketHolding::TAG)));

        // ADR-0087 point 6: the entrance app's pickup handover — Commerce tags
        // the one binding; none tagged finds nothing and refuses every
        // handover as `unavailable` (fail closed).
        $this->app->scoped(PickupHandover::class, fn (Application $app): PickupHandover => new PickupHandover($app->tagged(PickupHandover::TAG)));

        // These hold only boot-time registrations, which a long-lived worker
        // may safely share across requests.
        $this->app->singleton(ModuleGate::class);
        $this->app->scoped(RequestBrandLookup::class);
        $this->app->scoped(BrandFeatures::class);
        $this->app->singleton(SubjectTypeRegistry::class);
        $this->app->singleton(RoomSubjectRegistry::class);
        $this->app->singleton(NavigationRegistry::class);
        $this->app->singleton(McpToolRegistry::class);
        $this->app->singleton(HubRegistry::class);

        // Stateless readers over the registry and the cache (design §6): the
        // catalogue flattens boot-time registrations, the resolver reads the
        // cache per call — neither holds anything from a request.
        $this->app->singleton(HubCatalogue::class);
        $this->app->singleton(HubLayoutResolver::class);
        $this->app->singleton(SlotRegistry::class);
        $this->app->singleton(BlockRegistry::class);
        $this->app->singleton(ConsoleEventSources::class);
        $this->app->singleton(StorageMigrationRegistry::class);
        $this->app->singleton(CookieRegistry::class);
        $this->app->singleton(BrandFeatureRegistry::class);
        $this->app->singleton(BrandSettingsCardRegistry::class);

        // Console dashboards (#503): boot-time card and attention
        // registrations, shared like the slot registry; the selection reads
        // the request's scope and session, so it is scoped.
        $this->app->singleton(DashboardCards::class);
        $this->app->singleton(AttentionRegistry::class);
        $this->app->singleton(SearchRegistry::class);
        $this->app->singleton(AccountFootprints::class);
        $this->app->scoped(DashboardSelection::class);

        // The default answer to "where is this brand's privacy policy?" is
        // "nowhere" (#184). Compliance binds the real resolver in its own
        // provider, and `singletonIf` is what makes the order of the two
        // irrelevant: module providers register in composer's order, so a
        // plain `singleton()` here would overwrite Compliance's answer on any
        // deployment where Platform happens to register second. A contract
        // with no implementation at all would make `OperatorPresence` throw
        // rather than say "no link".
        $this->app->singletonIf(PublicLegalTexts::class, NoPublicLegalTexts::class);

        // Community binds the room activity reader; `singletonIf` so provider order cannot overwrite it.
        $this->app->singletonIf(RoomActivity::class, NoRoomActivity::class);

        // "Which texts must a signup agree to?" starts out as "none" (#350);
        // Compliance binds the real answer, `singletonIf` for the reason above.
        $this->app->singletonIf(SignupLegalTexts::class, NoSignupLegalTexts::class);

        // And the default answer to "what does this offer actually cost?" is
        // "nobody here can say" (#234, D-COM-20). Commerce binds the real
        // calculator in its own provider; `singletonIf` for the reason above,
        // so provider order cannot overwrite it. Unlike
        // `Pages\RegistrantAudience`, which fails closed, this one fails soft:
        // the surface then prints the declared net amount with its
        // "excl. VAT" label rather than an end price.
        $this->app->singletonIf(EndPriceCalculator::class, NoEndPrices::class);

        // "Is this coupon code valid here?" starts as "no" (coupons spec §6):
        // Commerce binds the real answer in its own provider. Fails closed —
        // a code nobody can check is refused, never waved through.
        $this->app->singletonIf(CouponQuote::class, NoCouponQuote::class);

        // "Which payment methods can a ticket type enable?" starts out as the
        // bare keys, none connected (ADR-0091 point 5): Commerce binds the
        // brand's real accounts in its own provider. Fails soft — the type
        // editor still works; `singletonIf` for the reason above.
        $this->app->singletonIf(PaymentMethodCatalogue::class, NoPaymentMethodCatalogue::class);

        // "What does a row's new size cost the quota?" starts as "nobody can
        // say" (ADR-0090, #611): Registration binds the real ledger in its
        // own provider. Fails closed — a row move that cannot correct the
        // quota is refused, never waved through.
        $this->app->singletonIf(SeatUnitLedger::class, NoSeatUnitLedger::class);

        // "Is a whole row free for this row ticket?" starts as "no row"
        // (ADR-0090, #612): Resources binds the real contract in its own
        // provider. Fails closed — a row ticket is sold out, never sold
        // without a row.
        $this->app->singletonIf(RowSeating::class, NoRowSeating::class);

        // The categories a person can pick a place in start as "none" (#803):
        // Resources binds the real answer for the crew list's seat column.
        $this->app->singletonIf(SeatCategories::class, NoSeatCategories::class);

        // "How full is this event?" starts as "nobody can say" (D-EVT-16,
        // #623): Registration binds the real answer in its own provider, the
        // `ticket-stats` block's event-wide sum. Fails closed — the event
        // hero draws no capacity bar without it; `singletonIf` for the
        // reason above.
        $this->app->singletonIf(EventCapacity::class, NoEventCapacity::class);
        // The ticket types of an event for Admission's badge rules (#759); Registration binds the real one.
        $this->app->singletonIf(EventTicketTypes::class, NoEventTicketTypes::class);

        // "Which ticket types may a visitor be told about?" starts as "none"
        // (D-PUB-01, #757): Registration binds the real answer, the offers of
        // the public event page. Fails closed, for the reason above.
        $this->app->singletonIf(PublicTicketOffers::class, NoPublicTicketOffers::class);

        // "Which sponsor may another module show?" starts out as "none"
        // (competition sponsors and prizes design D-CSP-04): Sponsoring binds
        // the real answer in its own provider. `singletonIf`, so provider
        // order cannot overwrite it.
        $this->app->singletonIf(SponsorDisplay::class, NoSponsorDisplay::class);

        // "In which time zone does this brand's day run?" starts out as the
        // application's own (console dashboard, 0.27.0). Messaging binds the
        // per-brand resolver in its own provider; `singletonIf`, so provider
        // order cannot overwrite it.
        $this->app->singletonIf(BrandTimezones::class, ApplicationBrandTimezones::class);

        // "Which event is next, which came before?" starts out as "none
        // known" (ADR-0015 step 2 R10). Event binds its reader over the
        // `events` table in its own provider; `singletonIf`, so provider
        // order cannot overwrite it.
        $this->app->singletonIf(EventTimeline::class, NoEventTimeline::class);

        // Who else names a sponsor (D-CSP-08): the counters modules tag.
        // Scoped like `EventAudience`, so nothing outlives the request.
        $this->app->scoped(SponsorUsage::class, fn (Application $app): SponsorUsage => new SponsorUsage($app->tagged(SponsorUsage::TAG)));

        // And "who can name this id for a picker?" starts out as "nobody"
        // (ADR-0066 §7.3, D-CPL-11). Each module registers a provider for the
        // kinds it owns from its own `registerTargetProviders()`; the empty
        // registry is the honest default for a build without them, and
        // `singletonIf` keeps provider order from replacing a registry
        // another provider has already filled.
        $this->app->singletonIf(TargetDirectory::class);

        // Config-derived and request-free: which kind of instance this is
        // does not change between two requests a worker serves.
        $this->app->singleton(DeploymentEnvironment::class);

        // The same, for which build runs (D-PLT-16, D-PLT-17): the one reader
        // of `app.version`, `app.commit` and `app.build_date`.
        $this->app->singleton(InstanceVersion::class);

        // The locale vocabulary reads config, the resolver reads models it is
        // handed and the scoped contexts at call time (ADR-0068 §4) — neither
        // captures anything from a request.
        $this->app->singleton(Locales::class);
        $this->app->singleton(LocaleResolver::class);

        // Scoped, not singleton: DiskResolver memoizes built filesystems —
        // including a brand's own bucket (ADR-0043 point 6) — and those must
        // not survive into the next request an Octane worker serves.
        $this->app->scoped(DiskResolver::class);

        // Scoped: the CSP media origins depend on the request's brand(s) (#399).
        $this->app->scoped(MediaOrigins::class);

        // Scoped for the same reason: it memoizes resolved media URLs, which
        // depend on the brand's storage settings and must not outlive the
        // request that resolved them.
        $this->app->scoped(BrandIdentityResolver::class);

        // Scoped: it holds the scoped BrandContext (ADR-0074); a singleton
        // would pin the first request's brand into the worker.
        $this->app->scoped(ThemeSelectionResolver::class);

        // Scoped: it memoizes "is this viewer a registrant of this brand" so
        // a menu full of registrant pages asks Registration once per
        // request, and not once per worker lifetime. Platform binds no
        // `Pages\RegistrantAudience` itself — Registration does, against
        // its own table — and `PageAccess` resolves it lazily, failing
        // closed when nothing is bound.
        $this->app->scoped(PageAccess::class);
    }

    /**
     * Every mail the application sends passes the non-production guard
     * (GitLab #68, ADR-0053) — Fortify's notifications and Messaging's
     * channel alike, which is why it hangs on the mailer's own event rather
     * than on any one sender. Registered here because Platform owns the
     * notion of "which kind of instance is this".
     */
    protected function registerListeners(): void
    {
        Event::listen(MessageSending::class, GuardNonProductionMail::class);

        // Admission's participant events feed the `hub_access` projection
        // (design §5.1, ADR-0004): Platform learns who is admitted to what
        // from these alone and never reads Admission's presence table.
        Event::listen(ParticipantAdmitted::class, [ProjectHubAccess::class, 'handleAdmitted']);
        Event::listen(ParticipantPresenceChanged::class, [ProjectHubAccess::class, 'handlePresenceChanged']);
        // The row mirrors `admission_id` and Resources' hub link is built
        // out of it, so a survivor replacing a revoked admission has to
        // reach the mirror too (D-HUB-01's survivor rule).
        Event::listen(ParticipantAdmissionReplaced::class, [ProjectHubAccess::class, 'handleAdmissionReplaced']);
        Event::listen(ParticipantHubAccessEnded::class, [ProjectHubAccess::class, 'handleEnded']);

        // Event's layout event feeds the `hub_layouts` projection the same
        // way (design §6): Platform holds a copy of the operator's
        // composition and never reads Event's table.
        Event::listen(EventHubLayoutChanged::class, ProjectHubLayout::class);

        Event::listen(ReportFiled::class, [RecordInteractionMetrics::class, 'filed']);
        Event::listen(ReportResolved::class, [RecordInteractionMetrics::class, 'resolved']);

        // #285: what Platform holds about a person follows an account merge
        // (Identity's contract event; ungated, inside the merge transaction).
        Event::listen(AccountsMerged::class, MovePlatformDataOnAccountsMerged::class);

        $this->registerBrandCacheInvalidation();
    }

    /**
     * 0.24.0 §4a: every write to what `BrandCache` holds bumps a version
     * after commit. One observer on each source model sees every Eloquent
     * write whatever path made it; Pennant's own events cover the module and
     * feature toggles. `InvalidateBrandCache` has the table.
     */
    private function registerBrandCacheInvalidation(): void
    {
        foreach ([Brand::class, BrandDomain::class, Operator::class, BrandMenuItem::class, StaticPage::class, FooterLink::class, FooterColumn::class, Theme::class, ThemeFont::class, BrandStorageSetting::class, MediaItem::class] as $model) {
            $model::observe(InvalidateBrandCache::class);
        }

        Event::listen([FeatureUpdated::class, FeatureDeleted::class], [InvalidateBrandCache::class, 'featureUpdated']);
        Event::listen([FeatureUpdatedForAllScopes::class, FeaturesPurged::class, AllFeaturesPurged::class], [InvalidateBrandCache::class, 'featuresChangedForEveryone']);
    }

    /**
     * The `hub_access` projection is the one thing Platform holds about a
     * person rather than about a brand (design §9); Compliance exports and
     * erases it through this handler like every other module's.
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new HubAccessGdprHandler);
    }

    /**
     * Platform's own baseline block types; other modules contribute theirs
     * through the same hook (e.g. Event's `event-hero`/`countdown` via
     * `EventServiceProvider::registerBlockTypes()`).
     */
    protected function registerBlockTypes(): void
    {
        $registry = $this->app->make(BlockRegistry::class);

        $registry->register(new TextBlock);
        $registry->register(new HeroBlock);
        $registry->register(new CardsBlock);
        $registry->register(new SocialLinksBlock);
        $registry->register(new InstanceVersionBlock($this->app->make(InstanceVersion::class)));
    }

    /**
     * A static page takes the interactions section (likes, reports,
     * comments) when its editors switch it on (#802, ADR-0076).
     */
    protected function registerSubjectTypes(): void
    {
        $this->app->make(SubjectTypeRegistry::class)->register(new StaticPageSubjectType);
    }

    /**
     * #90 (D-ANA-01): the brand's Plausible site, a card on the brand edit
     * page. Shown only where the deployment has a Plausible instance and to a
     * viewer who may save it; the closure runs per request and resolves its
     * bindings itself (.ai/rules/providers.md).
     */
    protected function registerBrandSettingsCards(): void
    {
        $this->app->make(BrandSettingsCardRegistry::class)->register(
            new BrandSettingsCard(
                component: 'platform/admin/BrandAnalyticsCard',
                props: static function (Brand $brand): ?array {
                    $settings = app(AnalyticsSettings::class);

                    if ($settings->instanceUrl() === null || ! app(ActionDispatcher::class)->can(UpdateBrandAnalytics::class, $brand)) {
                        return null;
                    }

                    return [
                        'brandId' => (string) $brand->getKey(),
                        'scriptId' => $brand->analytics_script_id,
                        'instanceUrl' => $settings->instanceUrl(),
                        // Whether this deployment sends anything at all right
                        // now (production, or switched on): the card says so,
                        // because a saved id on a staging instance does nothing.
                        'instanceOn' => $settings->instanceOn(),
                    ];
                },
            ),
        );
    }

    /**
     * The cookies Platform itself sets. `config('session.cookie')` is a
     * brand-prefixed pattern resolved at request time (`Str::slug(APP_NAME)
     * .'-session'` at boot) — declared here as the boot-time value, and the
     * purpose text says the actual name carries the brand.
     */
    protected function registerCookies(): void
    {
        $this->app->make(CookieRegistry::class)->register(
            new CookieDeclaration(config('session.cookie'), 'Keeps you signed in and holds what you are doing on this site between two clicks.', CookieCategory::Necessary, 'session', 'platform'),
            new CookieDeclaration('XSRF-TOKEN', 'Protects forms against being submitted by another site on your behalf.', CookieCategory::Necessary, 'session', 'platform'),
            new CookieDeclaration(CookiePreferences::COOKIE, 'Remembers the choice you make in this dialog.', CookieCategory::Necessary, '1 year', 'platform'),
            new CookieDeclaration('appearance', 'Remembers whether you chose the light or dark appearance.', CookieCategory::Functional, '1 year', 'platform'),
            new CookieDeclaration('sidebar_state', 'Remembers whether you collapsed the console sidebar.', CookieCategory::Functional, '7 days', 'platform'),
        );
    }

    /**
     * The media library's files and the operator's font list (ADR-0043). Platform owns the copier;
     * each module describes and repoints its own records.
     */
    protected function registerStorageMigrations(): void
    {
        $registry = $this->app->make(StorageMigrationRegistry::class);
        $registry->register(new MediaStorageMigration);
        $registry->register(new ThemeFontStorageMigration);
    }

    /**
     * Static pages and media library files in the console search (#677,
     * D-SRC-09), each read through its list's own Query.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new StaticPageSearchSource);
        $registry->add(new MediaSearchSource);
    }

    /**
     * Operator-console entries (ADR-0029). Modules add their own admin-area
     * items the same way; the registry filters by capability at render time.
     */
    /**
     * D-MCP-05: Platform's `/v1` endpoints as tools. Nothing here is automatic;
     * each line is a decision about one endpoint; the registry is the inventory
     * and `McpToolCoverageTest` compares it with the `/v1` route list.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_brands', 'platform', 'api.v1.brands.index', 'List brands', 'Lists the brands you may work in, with their slug, name and domains', capabilities: []),
            new McpToolSpec('get_brand', 'platform', 'api.v1.brands.show', 'Show a brand'),
            new McpToolSpec('create_brand', 'platform', 'api.v1.brands.store', 'Create a brand', 'Operator-only. hosts: the first is the primary; a host answers for exactly one brand, console, API or MCP.'),
            new McpToolSpec('update_brand', 'platform', 'api.v1.brands.update', 'Replace a brand\'s identity and hosts', 'Operator-only. Replaces the whole form: send every field, hosts included. A host left out stops answering for the brand, so visitors on it get nothing.', true, true),
            new McpToolSpec('get_brand_modules', 'platform', 'api.v1.brands.modules.show', 'Show which modules and features a brand has on'),
            new McpToolSpec('set_brand_modules', 'platform', 'api.v1.brands.modules.update', 'Switch modules on or off for a brand', 'Operator-only. Switching a module off hides its pages, navigation and UI for that brand at once; the data stays. Only the named modules change. A shop goes offline when its commerce or registration module is switched off.', true, true),
            new McpToolSpec('set_brand_features', 'platform', 'api.v1.brands.features.update', 'Switch brand features on or off', 'Operator-only. Only the named features change; switching one off hides what it adds for that brand.', true, true),
            new McpToolSpec('get_operator', 'platform', 'api.v1.operator', 'Show the operator'),
            new McpToolSpec('run_backfill', 'platform', 'api.v1.brands.backfills', 'Run a named backfill', null, true, true),
            new McpToolSpec('set_footer_links', 'platform', 'api.v1.brands.footer-links', 'Set the footer links of a brand', null, true, true),
            new McpToolSpec('list_media', 'platform', 'api.v1.brands.media', 'List a brand\'s media library', 'Files of the brand\'s library to pick by id, e.g. a sponsor logo (landscape: true). Uploading is done in the console.'),
            new McpToolSpec('get_import_summary', 'platform', 'api.v1.imports.summary', 'Summarise imported data'),
            new McpToolSpec('list_static_pages', 'platform', 'api.v1.brands.static-pages.index', 'List the pages of a brand'),
            new McpToolSpec('get_static_page', 'platform', 'api.v1.brands.static-pages.show', 'Show a page with its blocks'),
            new McpToolSpec('delete_static_page', 'platform', 'api.v1.brands.static-pages.destroy', 'Delete a page', 'The page disappears for visitors at once.', true, true),
            new McpToolSpec('delete_media', 'platform', 'api.v1.brands.media.destroy', 'Delete a file of a brand\'s media library', 'Refused while a page, brand mark or other record still uses the file.', true, true),
            new McpToolSpec('get_brand_menu', 'platform', 'api.v1.brands.menu.show', 'Show a brand\'s menu'),
            new McpToolSpec('set_brand_menu', 'platform', 'api.v1.brands.menu.update', 'Replace a brand\'s whole menu', 'Replaces the whole menu as sent: read it first and send every entry. Children name their parent by key.', true, true),
            new McpToolSpec('get_brand_footer', 'platform', 'api.v1.brands.footer.show', 'Show a brand\'s own footer'),
            new McpToolSpec('set_footer_columns', 'platform', 'api.v1.brands.footer-columns', 'Replace the footer columns of a brand', 'Replaces all columns as sent (at most 4).', true, true),
            new McpToolSpec('get_brand_theme', 'platform', 'api.v1.brands.theme.show', 'Show a brand\'s theme and theme settings'),
            new McpToolSpec('export_brand_theme', 'platform', 'api.v1.brands.theme.export', 'Export a brand\'s theme with every token at its effective value'),
            new McpToolSpec('set_brand_theme', 'platform', 'api.v1.brands.theme.update', 'Replace a brand\'s theme', 'Replaces the whole document as sent: tokens, darkTokens, shape, fonts. Colours must pass the contrast check or it is refused.', true, true),
            new McpToolSpec('set_brand_theme_settings', 'platform', 'api.v1.brands.theme.settings', 'Set which catalogue themes a brand offers and its default', null, true, true),
            new McpToolSpec('reset_brand_theme_choices', 'platform', 'api.v1.brands.theme.reset-choices', 'Reset every visitor\'s own theme choice on a brand', 'Everybody follows the brand default again.', true, true),
            new McpToolSpec('list_theme_catalogue', 'platform', 'api.v1.theme-catalogue.index', 'List the catalogue themes'),
            new McpToolSpec('create_catalogue_theme', 'platform', 'api.v1.theme-catalogue.store', 'Create a catalogue theme', 'Operator-only. Same document as a brand theme, plus a name.'),
            new McpToolSpec('update_catalogue_theme', 'platform', 'api.v1.theme-catalogue.update', 'Replace a catalogue theme', 'Operator-only. Replaces the whole document as sent; brands offering it change at once.', true, true),
            new McpToolSpec('duplicate_catalogue_theme', 'platform', 'api.v1.theme-catalogue.duplicate', 'Copy a catalogue theme'),
            new McpToolSpec('delete_catalogue_theme', 'platform', 'api.v1.theme-catalogue.destroy', 'Delete a catalogue theme', 'Refused while a brand offers it or defaults to it.', true, true),
            new McpToolSpec('export_catalogue_theme', 'platform', 'api.v1.theme-catalogue.export', 'Export a catalogue theme with every token at its effective value'),
            new McpToolSpec('list_theme_fonts', 'platform', 'api.v1.theme-fonts.index', 'List the fonts themes can name'),
            new McpToolSpec('update_theme_font', 'platform', 'api.v1.theme-fonts.update', 'Replace a font\'s name, family, weights and styles', 'Operator-only. The family cannot change while a theme uses it.', true, true),
            new McpToolSpec('delete_theme_font', 'platform', 'api.v1.theme-fonts.destroy', 'Delete a font', 'Refused while a theme uses its family.', true, true),
            new McpToolSpec('set_static_page', 'platform', 'api.v1.brands.static-pages', 'Set a static page of a brand', null, true, true),
        );

        // Roles and rights are API-only (operator's decision, #741): a model that can hand out capabilities is a
        // different risk from one that reads. The Actions refuse what the caller does not hold, and audit.
        foreach ([
            'api.v1.roles.index' => 'Roles and rights are API-only.',
            'api.v1.roles.show' => 'Roles and rights are API-only.',
            'api.v1.roles.candidates' => 'Roles and rights are API-only.',
            'api.v1.roles.store' => 'Creating a role is a grant of rights: API-only (operator\'s decision, #741).',
            'api.v1.roles.update' => 'Changing what a role grants is a grant of rights: API-only (operator\'s decision, #741).',
            'api.v1.roles.assign' => 'Giving a role to a person is a grant of rights: API-only (operator\'s decision, #741).',
            'api.v1.operator.settings.show' => 'The operator\'s legal seller and contact: API-only (operator\'s decision, #741).',
            'api.v1.operator.settings.update' => 'The operator\'s legal seller prints on invoices: API-only (operator\'s decision, #741).',
            'api.v1.brands.storage-settings.show' => 'Storage settings carry credentials: API-only (operator\'s decision, #741).',
            'api.v1.brands.storage-settings.update' => 'Storage settings carry credentials and an endpoint: API-only (operator\'s decision, #741).',
            'api.v1.brands.moderation.index' => 'Comment moderation is API-only (scout decision, #741): the words are personal data.',
            'api.v1.brands.moderation.approve' => 'Comment moderation is API-only (scout decision, #741).',
            'api.v1.brands.moderation.hide' => 'Comment moderation is API-only (scout decision, #741).',
            'api.v1.brands.moderation.remove' => 'Comment moderation is API-only (scout decision, #741).',
            'api.v1.brands.moderation.resolve' => 'Closing reports can remove another module\'s subject or reset a person\'s profile: moderation is API-only (operator\'s decision, #741).',
            'api.v1.brands.roles.sync' => 'Syncing roles rewrites the default roles of every brand: role writes are API-only (D-V1-09).',
            'api.v1.roles.revoke' => 'Taking a role from a person changes rights: API-only (operator\'s decision, #741).',
        ] as $route => $reason) {
            $tools->exempt($route, $reason);
        }

        // Files that become themes or fonts are binary parts, which a tool call does not carry (operator's decision, #736, #741).
        foreach ([
            'api.v1.brands.theme.import' => 'A theme file is a binary multipart part, which a tool call does not carry (operator\'s decision, #736); set the theme with set_brand_theme instead.',
            'api.v1.theme-catalogue.import' => 'A theme file is a binary multipart part, which a tool call does not carry (operator\'s decision, #736); create the theme with create_catalogue_theme instead.',
            'api.v1.theme-fonts.store' => 'A font is a binary multipart part, which a tool call does not carry (operator\'s decision, #736); API-only.',
        ] as $route => $reason) {
            $tools->exempt($route, $reason);
        }

        $tools->exempt('api.v1.brands.media.store', 'A file upload is a binary multipart part, which a tool call does not carry (operator\'s decision, #736); the sponsor logo journey is API-only.');
    }

    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'platform',
                label: 'Dashboard',
                url: '/admin',
                icon: 'layout-dashboard',
                order: 0,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'd',
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Brands',
                url: '/admin/brands',
                icon: 'store',
                order: 10,
                query: BrandsQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'b',
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Pages',
                url: '/admin/pages',
                icon: 'file-text',
                order: 11,
                query: StaticPagesAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
                group: 'content',
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Menu',
                url: '/admin/menu',
                icon: 'menu',
                order: 11,
                query: BrandMenuQuery::class,
                area: NavigationItem::AREA_ADMIN,
                group: 'content',
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Media',
                url: '/admin/media',
                icon: 'image',
                order: 12,
                query: MediaItemsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Storage',
                url: '/admin/storage-settings',
                icon: 'hard-drive',
                order: 13,
                query: StorageBrandsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Moderation',
                url: '/admin/moderation',
                icon: 'shield-alert',
                order: 22,
                query: ModerationCommentsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Operator',
                url: '/admin/settings/operator',
                icon: 'building',
                order: 15,
                query: OperatorQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Footer',
                url: '/admin/settings/footer',
                icon: 'panel-bottom',
                order: 16,
                query: FooterLinksQuery::class,
                area: NavigationItem::AREA_ADMIN,
                group: 'content',
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Themes',
                url: '/admin/theme-catalogue',
                icon: 'palette',
                order: 17,
                query: CatalogueThemesQuery::class,
                area: NavigationItem::AREA_ADMIN,
                group: 'theming',
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Fonts',
                url: '/admin/theme-fonts',
                icon: 'type',
                order: 18,
                query: ThemeFontsQuery::class,
                area: NavigationItem::AREA_ADMIN,
                group: 'theming',
            ),
            // The brand shell's own navigation. Registered here so the
            // topbar has a source rather than a hardcoded array; other
            // modules add their brand-facing entries the same way.
            new NavigationItem(
                module: 'platform',
                label: 'Home',
                url: '/',
                icon: 'house',
                order: 0,
                area: NavigationItem::AREA_BRAND,
            ),
            // The packages' own dashboards and the health page are Blade, not
            // Inertia: `external` makes the shell render a plain anchor, the
            // same way `DiagnosticsCard` already does. Their paths are config
            // (the chart may move them), so they are read from it here too.
            new NavigationItem(
                module: 'platform',
                label: 'Diagnostics',
                url: '/'.config('pulse.path'),
                icon: 'activity',
                order: 90,
                visible: static fn (): bool => self::viewsDiagnostics(),
                area: NavigationItem::AREA_ADMIN,
                external: true,
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Queues',
                url: '/'.config('horizon.path'),
                icon: 'list-checks',
                order: 91,
                visible: static fn (): bool => self::viewsDiagnostics(),
                area: NavigationItem::AREA_ADMIN,
                external: true,
                shortcut: 'q',
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Health',
                url: '/admin/health',
                icon: 'heart-pulse',
                order: 92,
                visible: static fn (): bool => self::viewsDiagnostics(),
                area: NavigationItem::AREA_ADMIN,
                external: true,
            ),
            new NavigationItem(
                module: 'platform',
                label: 'Roles',
                url: '/admin/roles',
                icon: 'shield',
                order: 14,
                query: RolesQuery::class,
                area: NavigationItem::AREA_ADMIN,
                group: 'identity',
            ),
        );
    }

    /**
     * Platform's own card on the operator dashboard's `admin.dashboard` slot
     * (ADR-0003 enforcement point 3) — the console composes its landing page
     * the same way the per-event dashboard does.
     *
     * `static` because SlotRegistry is a singleton that outlives the request
     * under Octane, and a closure capturing `$this` would pin this provider
     * in memory with it.
     */
    protected function registerSlots(): void
    {
        $this->app->make(SlotRegistry::class)->add(
            slot: 'admin.dashboard',
            module: 'platform',
            component: 'platform/DiagnosticsCard',
            props: static fn (array $context): array => [
                'links' => self::diagnosticsLinks($context['user'] ?? null),
            ],
            order: 90,
        );
    }

    /**
     * The external diagnostics entries (Pulse, Horizon, Health) have no page
     * Query — they are the packages' own pages (umbrella §4.3): shown to
     * holders of `platform.view-diagnostics`, asked of the actor.
     */
    private static function viewsDiagnostics(): bool
    {
        $user = auth()->user();

        return $user !== null && Actor::fromPrincipal($user)->can(Permission::ViewDiagnostics);
    }

    /**
     * The packages' own dashboards, each behind the capability it needs.
     * Telescope is held apart on purpose (Permission::ViewRequestLog): it
     * records request bodies, so linking it is the power to read other
     * people's personal data — and it is a dev dependency, so it is only
     * offered where it is installed and outside production.
     *
     * @return list<array{label: string, url: string, description: string}>
     */
    private static function diagnosticsLinks(?Authenticatable $user): array
    {
        if ($user === null) {
            return [];
        }

        $actor = Actor::fromPrincipal($user);
        $links = [];

        if ($actor->can(Permission::ViewDiagnostics)) {
            $links[] = [
                'label' => 'Pulse',
                'url' => '/'.config('pulse.path'),
                'description' => __('How the application is behaving right now'),
            ];
            $links[] = [
                'label' => 'Horizon',
                'url' => '/'.config('horizon.path'),
                'description' => __('The queues, and what is stuck in them'),
            ];
            $links[] = [
                'label' => __('Health'),
                'url' => route('admin.health', absolute: false),
                'description' => __('Database, Redis, cache, scheduler and disk checks'),
            ];
        }

        if ($actor->can(Permission::ViewRequestLog)
            && class_exists(Telescope::class)
            && ! app()->isProduction()) {
            $links[] = [
                'label' => 'Telescope',
                'url' => '/'.config('telescope.path'),
                'description' => __('Request log — records request bodies, so it is a separate capability'),
            ];
        }

        return $links;
    }

    /**
     * Define one Pennant feature per gateable module (ADR-0003).
     *
     * The default is off. A brand opts a module in explicitly rather than
     * inheriting whatever happens to be installed — "the code is deployed" and
     * "this brand offers it" are different statements.
     */
    protected function registerFeatures(): void
    {
        $gate = $this->app->make(ModuleGate::class);

        foreach ($gate->gateableModuleNames() as $module) {
            Feature::define($gate->featureName($module), fn (): bool => false);
        }
    }

    /**
     * `ensure-module` is applied automatically by ModuleServiceProvider to
     * every gateable module's routes; modules never write it themselves.
     *
     * ResolveBrand fronting the `web` group is wired in bootstrap/app.php —
     * NOT here: the HTTP kernel syncs group definitions to the router after
     * providers boot, so a prepend from this provider is silently overwritten.
     */
    private function registerRouteMiddleware(): void
    {
        $router = $this->app->make(Router::class);

        $router->aliasMiddleware('ensure-module', EnsureModuleIsActive::class);
        $router->aliasMiddleware('ensure-feature', EnsureFeatureIsActive::class);

        // ADR-0080: the shop and the cart need a brand, nothing more — the
        // brand half of `ensure-feature`.
        $router->aliasMiddleware('ensure-brand', EnsureBrandContext::class);

        // ADR-0047 point 5: the waiting room's own enforcement point,
        // beside the two above. Unlike `ensure-feature`, this alias names
        // no feature — Commerce's bound `WaitingRoomGate` decides that
        // itself, so a module applying this alias (Registration's public
        // form) never names Commerce's feature string either.
        $router->aliasMiddleware('ensure-waiting-room', EnsureWaitingRoomAdmission::class);

        // The live hub's gate (design §7.1): `/live` is only for a member
        // admitted to a running event on this brand. Named as an alias so
        // the route reads what it requires, like the three above.
        $router->aliasMiddleware('ensure-active-event', EnsureActiveEvent::class);

        // The guest page cache (0.24.0 §4b): public pages opt in by this
        // name, `guest-page-cache:{seconds}` for their own TTL. Its slot in
        // the priority list (before EncryptCookies and StartSession) is set
        // in bootstrap/app.php, where the kernel's list lives.
        $router->aliasMiddleware('guest-page-cache', ServeGuestPageCache::class);
    }
}
