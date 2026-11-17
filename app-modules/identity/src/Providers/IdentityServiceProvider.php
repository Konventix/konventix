<?php

declare(strict_types=1);

namespace Konventix\Identity\Providers;

use Closure;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RedisStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Community\Events\ProfileFieldsResetRequested;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Gdpr\SubjectResolver;
use Konventix\Identity\Accounts\EloquentOpenAccountLookup;
use Konventix\Identity\Accounts\UnconfirmedAccounts;
use Konventix\Identity\Actions\SaveBrandSocialProviderOverrides;
use Konventix\Identity\Audience\MembershipBrandAudience;
use Konventix\Identity\BotGuard\SignupFormStamp;
use Konventix\Identity\Brands\BrandMembershipsMemberLookup;
use Konventix\Identity\Captcha\SignInFailures;
use Konventix\Identity\Console\AnnounceSocialIdentitiesCommand;
use Konventix\Identity\Console\DisableConsoleSsoCommand;
use Konventix\Identity\Console\PurgeUnconfirmedAccountsCommand;
use Konventix\Identity\Console\RefreshTorExitListCommand;
use Konventix\Identity\Console\ReplayProfilesCommand;
use Konventix\Identity\ConsoleSso\ConsoleOidcLoginOffer;
use Konventix\Identity\ConsoleSso\ConsoleOidcSettings;
use Konventix\Identity\Data\BrandSocialProviderCardData;
use Konventix\Identity\Data\ProviderOfferData;
use Konventix\Identity\Directory\MembershipUserDirectory;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Fortify\AuthenticateUser;
use Konventix\Identity\Fortify\CreateNewUser;
use Konventix\Identity\Fortify\ResetUserPassword;
use Konventix\Identity\Gdpr\IdentityGdprHandler;
use Konventix\Identity\Gdpr\IdentitySubjectResolver;
use Konventix\Identity\Http\Controllers\AccountRegistrationController;
use Konventix\Identity\Http\Controllers\PasskeyController;
use Konventix\Identity\Http\Middleware\BindPasskeyRelyingParty;
use Konventix\Identity\Http\Middleware\EnforceConsoleSsoOnly;
use Konventix\Identity\Http\Middleware\EnsureCredentialsAreStrings;
use Konventix\Identity\Http\Middleware\EnsureRecoveryCodesGrant;
use Konventix\Identity\Http\Middleware\EnsureSignupsOpen;
use Konventix\Identity\Http\Middleware\GuardSignupForm;
use Konventix\Identity\Http\Middleware\LimitFailedLoginsPerAccount;
use Konventix\Identity\Http\Middleware\RefuseResetForUnvouchedOidcAccount;
use Konventix\Identity\Http\Middleware\RequireAltchaChallenge;
use Konventix\Identity\Http\Responses\ConsentAwareLoginResponse;
use Konventix\Identity\Http\Responses\ConsentAwarePasskeyLoginResponse;
use Konventix\Identity\Http\Responses\ConsentAwareTwoFactorLoginResponse;
use Konventix\Identity\Http\Responses\GenericPasswordResetLinkResponse;
use Konventix\Identity\Imports\IdentityImportSummary;
use Konventix\Identity\Listeners\ApplyProfileFieldsReset;
use Konventix\Identity\Listeners\ClearUndeliverableOnSuppressionLifted;
use Konventix\Identity\Listeners\CountFailedLogin;
use Konventix\Identity\Listeners\CountSignInFailures;
use Konventix\Identity\Listeners\MarkUndeliverableOnSuppression;
use Konventix\Identity\Listeners\MintRecoveryCodesGrant;
use Konventix\Identity\Listeners\MoveIdentityDataOnAccountsMerged;
use Konventix\Identity\Listeners\RecordBrandMembership;
use Konventix\Identity\Listeners\SendWelcomeOnVerified;
use Konventix\Identity\Locales\UsersTableLocaleLookup;
use Konventix\Identity\Metrics\IdentityGauges;
use Konventix\Identity\Metrics\IdentityMetrics;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\Passkey;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\ForgetAvatarUrl;
use Konventix\Identity\Profile\MaskedEmail;
use Konventix\Identity\Queries\ConsoleOidcRoleMappingsQuery;
use Konventix\Identity\Queries\NewMembersQuery;
use Konventix\Identity\Queries\SocialProviderSettingsQuery;
use Konventix\Identity\Queries\UsersAdminQuery;
use Konventix\Identity\Search\AccountSearchSource;
use Konventix\Identity\Sessions\CacheSessionIndex;
use Konventix\Identity\Sessions\DatabaseSessionRepository;
use Konventix\Identity\Sessions\IndexedRedisSessionHandler;
use Konventix\Identity\Sessions\NullSessionRepository;
use Konventix\Identity\Sessions\RedisSessionIndex;
use Konventix\Identity\Sessions\RedisSessionIndexRepository;
use Konventix\Identity\Sessions\SessionIndex;
use Konventix\Identity\Sessions\SessionRepository;
use Konventix\Identity\Social\DiscordProvider;
use Konventix\Identity\Social\ProviderOnlyAccounts;
use Konventix\Identity\Social\SocialProvider;
use Konventix\Identity\Social\SocialProviderRegistry;
use Konventix\Identity\Social\SocialProviderSettings;
use Konventix\Identity\Social\SteamProvider;
use Konventix\Messaging\Contracts\BrandAudience;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Events\RecipientSuppressionAdded;
use Konventix\Messaging\Events\RecipientSuppressionLifted;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Accounts\OpenAccountLookup;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandMemberLookup;
use Konventix\Platform\Cookies\CookieDeclaration;
use Konventix\Platform\Cookies\CookieRegistry;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Enums\CookieCategory;
use Konventix\Platform\Features\BrandSettingsCard;
use Konventix\Platform\Features\BrandSettingsCardRegistry;
use Konventix\Platform\Legal\SignupLegalTexts;
use Konventix\Platform\Locales\UserLocaleLookup;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\OperatorPresence;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Users\UserDirectory;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse as FailedPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse as SuccessfulPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Laravel\Passkeys\Passkey as BasePasskey;
use Laravel\Passkeys\Passkeys;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use SocialiteProviders\Discord\DiscordExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Steam\SteamExtendSocialite;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Kernel module. Owns authentication, the slim User, 2FA and sessions.
 *
 * All Fortify wiring lives here rather than in a central application provider
 * (ADR-0003).
 */
class IdentityServiceProvider extends ModuleServiceProvider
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
        return 'identity';
    }

    public function boot(): void
    {
        parent::boot();

        $this->configureFortifyActions();
        BrandMembership::observe(ForgetAvatarUrl::class);
        $this->configureFortifyResponses();
        $this->configureFortifyViews();
        $this->configurePasskeys();
        $this->configureRateLimiting();
        $this->throttleUnhookedFortifyRoutes();

        // The signup gate as a named alias for the module's own social
        // completion routes (routes/web/identity.php); Fortify's register
        // routes get the class wrapped on above.
        Route::aliasMiddleware('signups-open', EnsureSignupsOpen::class);
        // #767, #768: the invisible guard, `signup-guard:social` on the module's
        // own completion route; `register.store` gets it wrapped on below.
        Route::aliasMiddleware('signup-guard', GuardSignupForm::class);

        $this->commands([ReplayProfilesCommand::class, AnnounceSocialIdentitiesCommand::class, DisableConsoleSsoCommand::class, PurgeUnconfirmedAccountsCommand::class, RefreshTorExitListCommand::class]);

        // #771: the daily cleanup of never-confirmed accounts. Registered
        // always, runs only while the switch is on (off by default).
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PurgeUnconfirmedAccountsCommand::class)
                ->dailyAt('04:10')
                ->when(fn (): bool => UnconfirmedAccounts::enabled());
        });

        // #534: the console sign-in counter (ADR-0059); #767-#769: the bot guard's.
        $this->app->make(MetricCatalog::class)->register(...IdentityMetrics::definitions());
        Prometheus::registerCollectorClasses([IdentityGauges::class]);
    }

    /**
     * ADR-0016: registration and login establish the user↔brand membership.
     *
     * `Registered => SendEmailVerificationNotification` is deliberately NOT
     * registered here, despite being Laravel's own default listener: every
     * `bootstrap/app.php` built on `Application::configure()` chains
     * `->withEvents()` unconditionally (`Illuminate\Foundation\Application::
     * configure()`), which registers the framework's own base
     * `Illuminate\Foundation\Support\Providers\EventServiceProvider` — an
     * empty `$listen` array, but its `booted()` hook always calls
     * `configureEmailVerification()`, which wires exactly this pair whenever
     * it is not already present. Registering it again here does not fail
     * (Laravel's dispatcher has no dedup), it doubles the send — the module
     * boots once, but the account then gets two identical verification
     * mails, invisible to an `assertSentTo()`-style assertion that only
     * checks "was one sent" (`AuthMailTest.php` is what caught it, asserting
     * an exact pushed count). `SendEmailVerificationNotification` calls
     * `$event->user->sendEmailVerificationNotification()` regardless of who
     * registered it, so `AuthMailer::sendVerification()` still runs — this
     * relies on Laravel's own wiring instead of duplicating it.
     */
    protected function registerListeners(): void
    {
        Event::listen(Login::class, RecordBrandMembership::class);

        // #770: the failed sign-in count behind the login form's ALTCHA challenge.
        Event::listen(Failed::class, CountSignInFailures::class);
        Event::listen(Login::class, CountSignInFailures::class);
        Event::listen(Registered::class, RecordBrandMembership::class);

        // #769: a failed password sign-in counts against the address's hourly budget.
        Event::listen(Failed::class, CountFailedLogin::class);

        // ADR-0048 point 5: the welcome that follows the first verification.
        Event::listen(Verified::class, SendWelcomeOnVerified::class);

        // D-IDP-18: the two moments a fresh set of recovery codes exists are
        // the only two that may reveal one — each mints the one-time grant
        // `EnsureRecoveryCodesGrant` spends on the GET route below.
        Event::listen(TwoFactorAuthenticationConfirmed::class, MintRecoveryCodesGrant::class);
        Event::listen(RecoveryCodesGenerated::class, MintRecoveryCodesGrant::class);

        // #110: a moderator's field reset on a profile; Identity owns the columns and images.
        Event::listen(ProfileFieldsResetRequested::class, ApplyProfileFieldsReset::class);

        // #285: the closed account's brand memberships and role assignments
        // move to the survivor inside the merge transaction. Ungated.
        Event::listen(AccountsMerged::class, MoveIdentityDataOnAccountsMerged::class);

        // #529: Messaging's suppression list is the inflow of the undeliverable
        // state - a hard bounce on an account's address marks it, a lift of
        // that suppression clears a hard-bounce mark. Events only (ADR-0004).
        Event::listen(RecipientSuppressionAdded::class, MarkUndeliverableOnSuppression::class);
        Event::listen(RecipientSuppressionLifted::class, ClearUndeliverableOnSuppressionLifted::class);
    }

    /**
     * #768: the Tor exit list, hourly. Fetching is bounded by its own timeouts;
     * `withoutOverlapping(10)` is only a net for a killed run, and a failed
     * fetch keeps the last list (`TorExitList`).
     */
    protected function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(RefreshTorExitListCommand::class)->hourlyAt(7)->withoutOverlapping(10);
        });
    }

    /**
     * The social drivers this deployment offers (decision log D-IDN-01,
     * amended twice: Steam and Discord; ADR-0082). Registering a driver here
     * is the whole cost of adding one — nothing downstream of
     * `SocialProviderRegistry` names a provider.
     *
     * Safe as a singleton: the drivers hold no request state, resolving
     * `request()` per call instead (see `SteamProvider::driver()`).
     */
    protected function registerBindings(): void
    {
        $this->app->tag([IdentityImportSummary::class], 'konventix.import-summary');

        // #534: the console sign-in settings, row before configuration.
        // Scoped, not singleton: a console save must be live on the next
        // request of the same worker (the `StripeCredentials` reasoning).
        $this->app->scoped(ConsoleOidcSettings::class);

        // ADR-0096: the MCP server asks for the person behind a token without importing the User model.
        $this->app->bind(OpenAccountLookup::class, EloquentOpenAccountLookup::class);

        $this->app->singleton(SocialProviderRegistry::class, function ($app): SocialProviderRegistry {
            $registry = new SocialProviderRegistry;

            $registry->register($app->make(SteamProvider::class));
            $registry->register($app->make(DiscordProvider::class));

            return $registry;
        });

        // #533 (ADR-0082): the sign-in switches and provider credentials,
        // read once per request. Scoped, never a singleton: under Octane a
        // value saved in the console must be live on the next request, and the
        // drivers in the singleton registry resolve this at call time.
        $this->app->scoped(SocialProviderSettings::class);

        // Community Socialite providers are not auto-discovered the way the
        // built-in ones are: the Manager package fires `SocialiteWasCalled`
        // exactly once, after boot, and each provider's listener extends
        // whatever factory instance exists at that moment. That was a plain
        // `Event::listen` here, and it passed every test — but Octane flushes
        // the factory before every request (config/octane.php `flush`, so a
        // cached driver holds no stale request), and the instance resolved
        // afterwards has never heard of Steam: "Driver [steam] not supported"
        // on every login of the dev cluster (found 2026-09-18). Extending on
        // every resolution covers the boot-time instance and each post-flush
        // one alike. `afterResolving` runs once the container has stored the
        // singleton, so the package's own `make(Factory)` inside returns this
        // very instance instead of recursing; the Manager's boot-time event
        // then merely re-extends an instance that already knows the driver.
        //
        // The container is the one the callback is handed, never `$this->app`.
        // Under Octane every request runs in a sandbox cloned from the worker's
        // base application (.ai/rules/listeners.md, #142), and it is the
        // sandbox that resolves the flushed factory anew. `SocialiteWasCalled`
        // extends whatever factory *its own* container makes — built from
        // `$this->app` it extended the base application's instance while the
        // request's sandbox instance had never heard of Steam: "Driver [steam]
        // not supported" on every login of the staging cluster, on the very
        // release that carried the afterResolving fix (v0.6.4, 2026-09-21).
        // Tests never notice, there both containers are the same object.
        $this->app->afterResolving(SocialiteFactory::class, function (SocialiteFactory $factory, Container $app): void {
            $event = $app->make(SocialiteWasCalled::class);

            (new SteamExtendSocialite)->handle($event);
            (new DiscordExtendSocialite)->handle($event);
        });

        // Compliance's public verification link resolves an address to an
        // account without ever importing Identity's User model (ADR-0004) —
        // see SubjectResolver's docblock.
        $this->app->bind(SubjectResolver::class, IdentitySubjectResolver::class);

        // Platform's LocaleResolver reads a person's locale by id without
        // importing User (ADR-0004, ADR-0068 §5). The resolver is a
        // singleton and keeps this instance; the lookup holds no state.
        $this->app->singleton(UserLocaleLookup::class, UsersTableLocaleLookup::class);

        // Messaging's announcement wave asks who belongs to a brand without
        // importing BrandMembership (ADR-0004, #354); stateless.
        $this->app->singleton(BrandAudience::class, MembershipBrandAudience::class);

        // Compliance's import grant asks who belongs to a brand without
        // importing BrandMembership (ADR-0004, #350). The lookup holds no
        // state and escapes the brand scope itself.
        $this->app->singleton(BrandMemberLookup::class, BrandMembershipsMemberLookup::class);

        // The console's role screen names and searches accounts without
        // importing User (ADR-0004, #377); stateless, escapes the scope itself.
        $this->app->singleton(UserDirectory::class, MembershipUserDirectory::class);

        $this->registerSessionIndex();
    }

    /**
     * The session list works on the redis driver too (D-IDP-17).
     *
     * Laravel 13 has no `RedisSessionHandler`:
     * `Illuminate\Session\SessionManager::createRedisDriver()` builds a plain
     * `CacheBasedSessionHandler` over the redis cache store, which stores an
     * opaque blob per id and records nothing about who owns it — so the
     * Security page could only ever offer a list on the database driver. The
     * creator below repeats that method's store wiring verbatim
     * (`session.store` falling back to the `redis` cache store,
     * `session.connection`, `session.prefix`) and swaps in
     * `Sessions\IndexedRedisSessionHandler`; `SessionManager::callCustomCreator()`
     * still wraps the result in `buildSession()`, so encryption and the
     * configured serialization are untouched and no env value or chart value
     * moves. `extend()` outranks the stock creator for the same name.
     *
     * The handler is a worker-lifetime object under Octane and gets no new
     * container between requests: `GiveNewApplicationInstanceToSessionManager`
     * is an empty method and `GiveNewApplicationInstanceToDatabaseSessionHandler`
     * re-containers a `DatabaseSessionHandler` only. It therefore resolves
     * request, user and IP per call and captures nothing at construction.
     *
     * Both bindings are `bind()`, never `singleton()`: each reads
     * `config('session.driver')`, and a test switches that between two
     * requests of one process (`.ai/rules/providers.md` — a boot-time
     * singleton freezes whatever it was built from).
     */
    private function registerSessionIndex(): void
    {
        Session::extend('redis', function (Container $app): IndexedRedisSessionHandler {
            $cache = clone $app->make('cache')->store(config('session.store') ?: 'redis');

            $store = $cache->getStore();

            // Stock `createRedisDriver()` calls these unconditionally; they
            // only exist on the redis store, and `session.store` can name any
            // store at all, so a misconfiguration produces the driver without
            // the connection override rather than a fatal error.
            if ($store instanceof RedisStore) {
                $store->setConnection(config('session.connection'));

                if ($prefix = config('session.prefix')) {
                    $store->setPrefix($prefix);
                }
            }

            return new IndexedRedisSessionHandler(
                $cache,
                (int) config('session.lifetime'),
                $app->make(SessionIndex::class),
            );
        });

        $this->app->bind(SessionIndex::class, fn (Container $app): SessionIndex => config('session.driver') === 'redis'
            ? $app->make(RedisSessionIndex::class)
            : $app->make(CacheSessionIndex::class));

        $this->app->bind(SessionRepository::class, fn (Container $app): SessionRepository => match ((string) config('session.driver')) {
            'database' => $app->make(DatabaseSessionRepository::class),
            'redis' => $app->make(RedisSessionIndexRepository::class),
            default => $app->make(NullSessionRepository::class),
        });
    }

    /**
     * The "remember me" cookie — set only when a person ticks the box, since
     * that tick is what makes persistent login not exempt under WP194 §3.2.
     */
    protected function registerCookies(): void
    {
        $this->app->make(CookieRegistry::class)->register(
            new CookieDeclaration('remember_web_*', 'Keeps you signed in across browser sessions — set only when you tick "remember me". The real cookie name carries a hash suffix Laravel generates per guard, hence the wildcard.', CookieCategory::Necessary, '5 years', 'identity'),
        );
    }

    /**
     * Accounts in the console search (#677), read through the account page's
     * own finder Query, not the list's (ADR-0016).
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new AccountSearchSource);
    }

    /**
     * Identity's operator-console entry (ADR-0029).
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'identity',
                label: 'Users',
                url: '/admin/users',
                icon: 'users',
                order: 20,
                query: UsersAdminQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'u',
            ),
            new NavigationItem(
                module: 'identity',
                label: 'Sign-in providers',
                url: '/admin/settings/sign-in',
                icon: 'log-in',
                order: 21,
                query: SocialProviderSettingsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            // #534: Settings › Console sign-in, operator-only; the entry
            // follows the page's own Query (ADR-0015).
            new NavigationItem(
                module: 'identity',
                label: 'Console sign-in',
                url: '/admin/settings/console-sso',
                icon: 'shield-check',
                order: 18,
                query: ConsoleOidcRoleMappingsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );
    }

    /** Identity's card in the dashboard's community zone (step-5 §6). */
    protected function registerDashboardCards(DashboardCards $cards): void
    {
        $cards->add(new DashboardCard(
            key: 'identity.new-members',
            module: 'identity',
            zone: DashboardCard::ZONE_COMMUNITY,
            component: 'identity/dashboard/NewMembersCard',
            endpoint: 'admin.dashboard.identity.new-members',
            query: NewMembersQuery::class,
            order: 10,
        ));
    }

    /**
     * #533: the brand edit page's "Sign-in with Steam and Discord" card. The
     * closure runs per request and resolves every scoped binding itself
     * (.ai/rules/providers.md); a viewer who may not save sees no card.
     */
    protected function registerBrandSettingsCards(): void
    {
        $this->app->make(BrandSettingsCardRegistry::class)->register(
            new BrandSettingsCard(
                component: 'identity/admin/SocialProviderBrandCard',
                props: static function (Brand $brand): ?array {
                    if (! app(ActionDispatcher::class)->can(SaveBrandSocialProviderOverrides::class, $brand)) {
                        return null;
                    }

                    $settings = app(SocialProviderSettings::class);
                    $providerOnlyAccounts = app(ProviderOnlyAccounts::class);
                    $brandId = (string) $brand->getKey();

                    return [
                        'brandId' => $brandId,
                        'providers' => array_map(
                            static fn (SocialProvider $provider): array => BrandSocialProviderCardData::ofProvider(
                                $provider,
                                $settings,
                                $brandId,
                                $providerOnlyAccounts->count($provider->key()),
                            )->toArray(),
                            app(SocialProviderRegistry::class)->all(),
                        ),
                    ];
                },
            ),
        );
    }

    private function configureFortifyActions(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // Replaces Fortify's default credential lookup entirely (SPEC.md
        // "Account lifecycle": a locked account must not authenticate even
        // with the correct password — see AuthenticateUser's docblock for why
        // this is the only enforcement point that reaches both the plain and
        // the two-factor-redirect login paths).
        Fortify::authenticateUsing(new AuthenticateUser);
    }

    /**
     * GitLab #205: the contract-consent gate at login. Fortify's two login
     * responses are the only place both the password and the two-factor
     * path pass through, and neither is a route the `require-consent` alias
     * could be put on.
     *
     * Rebound from `boot()`, not from `registerBindings()`: Fortify's own
     * provider binds these contracts in its `register()`, which runs after
     * every module provider's — a binding made in `register()` here is
     * silently overwritten, and the gate simply never fires.
     *
     * `bind`, not `singleton`: a response object answers one request.
     */
    private function configureFortifyResponses(): void
    {
        $this->app->bind(LoginResponseContract::class, ConsentAwareLoginResponse::class);
        $this->app->bind(TwoFactorLoginResponseContract::class, ConsentAwareTwoFactorLoginResponse::class);

        // The third login path (bugfix round 2026-09-21, Task 16). The
        // package's provider binds this one in *its* `register()` too, so
        // the same boot-time rebinding applies. The login page posts the
        // assertion through Inertia rather than as JSON so the gate — which
        // deliberately never redirects a JSON login — actually runs.
        $this->app->bind(PasskeyLoginResponseContract::class, ConsentAwarePasskeyLoginResponse::class);

        // ADR-0016/#18: one class answers both contracts, so "address not
        // found" and "reset link sent" produce the identical response —
        // see GenericPasswordResetLinkResponse's own docblock for why this
        // has to happen here and not by editing Fortify's stock responses.
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponseContract::class, GenericPasswordResetLinkResponse::class);
        $this->app->bind(FailedPasswordResetLinkRequestResponseContract::class, GenericPasswordResetLinkResponse::class);
    }

    /**
     * Passkeys as a sign-in method (bugfix round 2026-09-21, Task 16).
     * Fortify registers the seven routes and maps its config onto the
     * package's; this module supplies the ULID model and the one rule the
     * package cannot know: which accounts may not sign in at all.
     *
     * The authorisation callback is the passkey arm of
     * `Fortify\AuthenticateUser` — the package has already proven the
     * assertion when it runs, so what is left is the account-state check
     * that action makes after the password matches, with the same wording
     * for a locked account and the same silent refusal for a tombstone
     * (Anonymized) or a closed (Merged, #81) row. Without it a passkey
     * enrolled before the lock would walk straight past it.
     */
    private function configurePasskeys(): void
    {
        Passkeys::usePasskeyModel(Passkey::class);

        Passkeys::authorizeLoginUsing(function (Request $request, $user, BasePasskey $passkey): bool {
            if (! $user instanceof User) {
                return false;
            }

            if ($user->state === AccountState::Locked) {
                throw ValidationException::withMessages([
                    'credential' => [__('This account has been locked. Contact support to regain access.')],
                ]);
            }

            // #534: "SSO only" closes passkey sign-in on the console host for
            // everyone off the break-glass list — the account is only known
            // here, after the assertion was verified.
            if (app(OperatorContext::class)->hasOperator()) {
                $consoleSso = app(ConsoleOidcSettings::class);

                if ($consoleSso->ssoOnly() && ! $consoleSso->isBreakGlass($user->email)) {
                    throw ValidationException::withMessages([
                        'credential' => [__(EnforceConsoleSsoOnly::REFUSAL)],
                    ]);
                }
            }

            return $user->state === AccountState::Active;
        });
    }

    /**
     * Every auth page carries `operatorPresence` (#184, ADR-0054): whose
     * account this is, and which other brands of the operator it works on.
     * Spread here rather than shared from the Inertia middleware — it costs
     * three queries and exactly one component reads it, so the shop and every
     * member page must not pay for it (fix round 1). `app()` inside a provider
     * closure is this file's own idiom; the closures run per request, and a
     * captured instance would outlive one under Octane.
     */
    private function configureFortifyViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            // The "Sign up" link goes with the gate that would refuse it
            // (EnsureSignupsOpen): a link to a page that bounces back here
            // with an error is worse than no link.
            'canRegister' => Features::enabled(Features::registration()) && app(OperatorSettings::class)->signupsOpen(),
            'status' => $request->session()->get('status'),
            // #770: the widget appears once three sign-ins failed for this IP,
            // or for the address the last attempt carried (flashed back by the
            // refusal — the page cannot know an address nobody typed yet).
            // The server enforces the same rule on the submission either way.
            'altchaRequired' => (bool) config('altcha.login')
                && app(SignInFailures::class)->due($request->old(Fortify::username()), $request->ip()),
            // #534: the console's single sign-on — on the operator host while
            // it is switched on, null everywhere else.
            'consoleSso' => app(ConsoleOidcLoginOffer::class)->forLoginPage(),
            // #532: a person who cannot get in can still ask what we hold —
            // the public form lives on brand hosts, not on the console.
            'canRequestData' => app(BrandContext::class)->current() !== null,
            // #533: one button per provider this brand offers for log-in —
            // the operator's values on the console host, where no brand
            // resolves.
            'socialProviders' => array_values(array_filter(
                app(SocialProviderSettings::class)->offered(app(BrandContext::class)->id()),
                static fn (ProviderOfferData $offer): bool => $offer->login,
            )),
            ...app(OperatorPresence::class)->props(),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/Register', [
            // #770: sign-up always carries the ALTCHA widget while it is on.
            'altchaRequired' => (bool) config('altcha.signup'),
            // #350: one checkbox per policy version the brand requires.
            'legalTexts' => app(SignupLegalTexts::class)->required(),
            // #767: the hidden field and the signed time stamp, null while switched off.
            'botGuard' => app(SignupFormStamp::class)->props('register'),
            ...app(OperatorPresence::class)->props(),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            ...app(OperatorPresence::class)->props(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
            ...app(OperatorPresence::class)->props(),
        ]));

        // One route, two screens (#293, #529): an account that must change its
        // address — a placeholder with nothing a verification link could be
        // sent to, or an address that stopped receiving mail — gets the form
        // that collects one, in the matching variant (the placeholder wins when
        // both apply). Fortify's controller has already established the
        // account is unverified before this closure runs (`hasVerifiedEmail()`
        // is false while marked, U2).
        Fortify::verifyEmailView(function (Request $request) {
            $user = $request->user();

            if ($user instanceof User && $user->mustChangeEmail()) {
                $variant = $user->hasPlaceholderEmail() ? 'placeholder' : 'undeliverable';

                return Inertia::render('auth/SetEmail', [
                    'status' => $request->session()->get('status'),
                    'variant' => $variant,
                    'maskedEmail' => $variant === 'undeliverable' ? MaskedEmail::of($user->email) : null,
                    'hasPassword' => $user->hasPassword(),
                    ...app(OperatorPresence::class)->props(),
                ]);
            }

            return Inertia::render('auth/VerifyEmail', [
                'status' => $request->session()->get('status'),
                ...app(OperatorPresence::class)->props(),
            ]);
        });

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword', [
            ...app(OperatorPresence::class)->props(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge', [
            ...app(OperatorPresence::class)->props(),
        ]));
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request): Limit {
            $throttleKey = self::submittedAddress($request, Fortify::username()).'|'.$request->ip();

            return Limit::perMinute(5)->by($throttleKey);
        });

        // #253: named in `config/fortify.php` under `limiters.two-factor`.
        // Keyed on the login in progress, not on the e-mail — by the challenge
        // step the address is no longer in the request; what identifies the
        // attempt is `login.id` in the session (Fortify's
        // RedirectIfTwoFactorAuthenticatable puts it there). Falling back to
        // the session id covers a request that has no challenge at all, so a
        // caller cannot get an unlimited budget by not having one. The IP
        // joins the key so one attacker cannot spend another visitor's.
        //
        // Rotating the session to dodge this costs a fresh login, which the
        // `login` limiter above already caps at five a minute.
        //
        // Five a minute is the same generosity login gets: enough for someone
        // retyping a code off a phone, nowhere near enough to walk a
        // six-digit space or a recovery-code list.
        // The second limit is the one a pool of addresses cannot spend around
        // (review finding 7): with the IP in the key, a thousand sources buy a
        // thousand budgets against the same account, which is a six-digit
        // space in hours and a recovery-code list in far less. `login.id` is
        // the account, so the ceiling can be stated per account too — twenty a
        // minute, well above any human retyping a code and far below a sweep.
        RateLimiter::for('two-factor', function (Request $request): array {
            $attempt = self::challengedAccount($request);

            return [
                Limit::perMinute(5)->by('two-factor|'.$attempt.'|'.($request->ip() ?? 'unknown')),
                Limit::perMinute(20)->by('two-factor|account|'.$attempt),
            ];
        });

        // `POST user/confirm-password` (review finding 5) is the same shape of
        // endpoint one step further in: a password oracle behind nothing but a
        // session, and the gate in front of enabling and disabling two-factor
        // authentication and reading the recovery codes (Fortify's
        // `password.confirm` middleware). Whoever holds a stolen session cookie
        // could try passwords there without limit. Keyed on the authenticated
        // user rather than on anything submitted, with the same per-address
        // budget and account ceiling as the challenge above.
        RateLimiter::for('password-confirmation', function (Request $request): array {
            $account = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');

            return [
                Limit::perMinute(5)->by('password-confirmation|'.$account.'|'.($request->ip() ?? 'unknown')),
                Limit::perMinute(20)->by('password-confirmation|account|'.$account),
            ];
        });

        // Registration, forgot-password and reset-password: two limits each,
        // because the two abuses are different shapes. Per IP stops bulk
        // account creation and enumeration sweeps; per submitted address
        // stops one victim's inbox being flooded with reset mails from a
        // rotating set of addresses, which per-IP alone does not.
        //
        // Six a minute is what the rest of this application already uses for
        // the same shape of endpoint: `PUT /settings/password`, the public
        // GDPR endpoints, and Fortify's own e-mail verification.
        $perIpAndAddress = fn (string $name): Closure => function (Request $request) use ($name): array {
            $address = self::submittedAddress($request, 'email');

            return [
                Limit::perMinute(6)->by($name.'|ip|'.($request->ip() ?? 'unknown')),
                Limit::perMinute(6)->by($name.'|address|'.$address),
            ];
        };

        RateLimiter::for('registration', $perIpAndAddress('registration'));
        RateLimiter::for('password-reset', $perIpAndAddress('password-reset'));

        // `fortify.limiters.passkeys` (Task 16). The guest half hands out a
        // challenge and takes an assertion — there is no address to key on
        // before the assertion is verified, and a discoverable credential
        // names no account, so the budget is per address of origin only; a
        // stolen private key is not something a limiter defends against.
        // The signed-in half (registration options, store, delete) sits
        // behind `password.confirm`, itself limited above, and joins this
        // one so a confirmed session cannot mint challenges without bound.
        RateLimiter::for('passkeys', function (Request $request): Limit {
            return Limit::perMinute(10)->by('passkeys|'.($request->ip() ?? 'unknown'));
        });
    }

    /**
     * The address a limiter keys its per-account budget on, as a string that
     * exists whatever arrived.
     *
     * The `is_string` guard is the point (review finding 6): these closures run
     * before validation, on unauthenticated routes, so `email[]=a&email[]=b`
     * reaches them as an array. Cast straight to string that raises "Array to
     * string conversion", and `HandleExceptions` turns the warning into an
     * `ErrorException` — a 500 on `/login`, `/register`, `/forgot-password` and
     * `/reset-password`, reachable with nothing but a CSRF token. Anything that
     * is not a string shares one bucket, which is the right answer for input
     * that cannot be an address.
     */
    private static function submittedAddress(Request $request, string $key): string
    {
        $raw = $request->input($key);

        return is_string($raw)
            ? Str::transliterate(Str::lower($raw))
            : 'non-string';
    }

    /**
     * The account a two-factor challenge belongs to: `login.id` is what
     * Fortify's `RedirectIfTwoFactorAuthenticatable` writes into the session
     * after the password step. The session id stands in for a request that
     * carries no challenge at all, so a caller cannot buy an unlimited budget
     * by not having one.
     */
    private static function challengedAccount(Request $request): string
    {
        if (! $request->hasSession()) {
            return 'no-session';
        }

        $account = $request->session()->get('login.id');

        return is_scalar($account) ? (string) $account : $request->session()->getId();
    }

    /**
     * Registration, forgot-password and reset-password arrive from Fortify
     * with nothing but `guest:` on them (#253) — user enumeration,
     * reset-mail flooding and bulk account creation, all free. Fortify
     * exposes no configuration hook for these three the way it does for
     * login, verification and the two-factor challenge, so the routes it
     * registered are wrapped after the fact.
     *
     * Done in an `booted()` callback because Fortify's own service provider
     * registers the routes in its `boot()`, and provider boot order is not
     * ours to depend on. `route:cache` boots the application before it
     * serialises the collection, so the added middleware is cached too.
     *
     * The named limiters are defined in `configureRateLimiting()` above; each
     * caps per address of origin and per account. `EnsureCredentialsAreStrings`
     * rides along on the routes whose vendor controller reads the submitted
     * address before validating it (review finding 6).
     *
     * ADR-0016/#18 rides the same walk for a second reason: `register.store`
     * needs a different *controller*, not just extra middleware — Fortify's
     * stock `RegisteredUserController` cannot answer "this succeeded, but
     * there is no user to log in" (`AccountRegistrationController`'s
     * docblock). `Route::uses()` swaps only the action array; the name, URI,
     * and every middleware — including the two lines just added to it —
     * stay exactly as Fortify registered them.
     *
     * D-IDP-18 rides it for a third: `two-factor.recovery-codes` hands the
     * decrypted set to every GET for the life of the session, and Fortify
     * offers no hook for that controller either. Replacing the route (last
     * registration wins in `RouteCollection`) or `Fortify::ignoreRoutes()`
     * would buy nothing a middleware does not — `EnsureRecoveryCodesGrant`
     * turns the GET into a one-shot and leaves the vendor controller alone.
     */
    private function throttleUnhookedFortifyRoutes(): void
    {
        $credentials = EnsureCredentialsAreStrings::class;
        $signupsOpen = EnsureSignupsOpen::class;
        $signupGuard = GuardSignupForm::class;
        $relyingParty = BindPasskeyRelyingParty::class;
        $ssoOnly = EnforceConsoleSsoOnly::class;
        $unvouched = RefuseResetForUnvouchedOidcAccount::class;
        $altcha = RequireAltchaChallenge::class;

        $additions = [
            // The signup gate on both halves of the form (hotfix
            // 2026-09-13): the page, so a closed instance never shows a
            // form it would refuse, and the submission, so the page being
            // hidden is not the only thing in the way.
            'register' => [$signupsOpen],
            // #770: the proof of work, and #767, #768: the invisible guard, both after
            // the throttle so a stream of refused posts is still counted against the IP's budget.
            'register.store' => [$signupsOpen, 'throttle:registration', $credentials, $altcha.':signup', $signupGuard.':register'],
            'password.email' => ['throttle:password-reset', $credentials, $ssoOnly.':reset-link', $unvouched.':link'],
            'password.update' => ['throttle:password-reset', $credentials, $ssoOnly.':reset', $unvouched.':submit'],
            // Review finding 5: Fortify offers no limiter hook for this one
            // either, and it is a password oracle behind a session.
            'password.confirm.store' => ['throttle:password-confirmation'],
            // Already throttled through `fortify.limiters.login`; it joins the
            // list for the credential guard alone (review finding 6).
            // #770: after three failed sign-ins for this address or IP the challenge is
            // asked for (`RequireAltchaChallenge`); #769: then the ceiling per submitted
            // address across all IPs. A refused challenge never reaches authentication,
            // so it does not count as a failed login.
            'login.store' => [$credentials, $ssoOnly.':password', $altcha.':login', LimitFailedLoginsPerAccount::class],
            // D-IDP-18: the reveal needs a grant minted moments earlier by
            // `MintRecoveryCodesGrant`, and spends it. Only the GET — the
            // POST that regenerates is how a person who lost the codes gets
            // a new set, and it mints the grant this one then consumes.
            'two-factor.recovery-codes' => [EnsureRecoveryCodesGrant::class],
            // Task 16: the relying party follows the request host on every
            // passkey route — `BindPasskeyRelyingParty`'s docblock has the
            // why. `passkey.destroy` also swaps its controller below.
            'passkey.login-options' => [$relyingParty],
            'passkey.login' => [$relyingParty],
            'passkey.confirm-options' => [$relyingParty],
            'passkey.confirm' => [$relyingParty],
            'passkey.registration-options' => [$relyingParty],
            'passkey.store' => [$relyingParty],
            'passkey.destroy' => [$relyingParty],
            // #534 (R4): "SSO only" also closes social sign-in on the console
            // host; brand hosts never resolve an operator and pass through.
            'social.redirect' => [$ssoOnly.':social'],
            'social.callback' => [$ssoOnly.':social'],
        ];

        // Fortify registers both halves of the reset form as `guest`, so a
        // signed-in person who opens the mail link is bounced to the
        // dashboard instead of the form. The link is the credential here —
        // `NewPasswordController` resolves the account from token + email,
        // never from the session — so the guard protects nothing and only
        // strands the person who requested the reset while still signed in
        // elsewhere (a Steam-only account setting its first password, say).
        $guest = 'guest:'.config('fortify.guard');
        $openToSignedIn = ['password.reset', 'password.update'];

        $this->app->booted(function () use ($additions, $guest, $openToSignedIn): void {
            // By name, but walked rather than looked up: RouteServiceProvider
            // refreshes the collection's name lookup in a `booted` callback of
            // its own, and ours is registered first — `getByName()` here still
            // answers null for a route that is very much registered.
            foreach (Route::getRoutes()->getRoutes() as $route) {
                self::adjustRoute($route, $additions, $guest, $openToSignedIn);
            }
        });
    }

    /**
     * One route of the walk above. Every adjustment is by name, so a route
     * without one (`/up`, `broadcasting/auth`, the `.well-known` documents)
     * is left alone: looking it up as `$additions[null]` is a PHP 8.5
     * deprecation, logged once per unnamed route on every boot (#794).
     *
     * @internal public for the test only
     *
     * @param  array<string, list<string>>  $additions
     * @param  list<string>  $openToSignedIn
     */
    public static function adjustRoute(RoutingRoute $route, array $additions, string $guest, array $openToSignedIn): void
    {
        $name = $route->getName();

        if ($name === null) {
            return;
        }

        $middleware = $additions[$name] ?? null;

        if ($middleware !== null) {
            $route->middleware($middleware);
        }

        if (in_array($name, $openToSignedIn, true)) {
            // `Route::middleware()` only ever appends, so the array is
            // rewritten in place; the cached resolution is dropped with it
            // in case anything gathered it already.
            $route->action['middleware'] = array_values(array_filter(
                (array) ($route->action['middleware'] ?? []),
                fn (string $middlewareName): bool => $middlewareName !== $guest,
            ));
            $route->computedMiddleware = null;
        }

        if ($name === 'register.store') {
            $route->uses([AccountRegistrationController::class, 'store']);
        }

        // Same swap for the same reason: the package's `destroy` says 403 for
        // another account's passkey, this module's says 404
        // (`PasskeyController`'s docblock).
        if ($name === 'passkey.destroy') {
            $route->uses([PasskeyController::class, 'destroy']);
        }
    }

    /**
     * The account itself, and the one handler with a genuinely hard question
     * in it — see the class docblock on why a per-brand request does not
     * anonymize an operator-wide account.
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new IdentityGdprHandler);
    }

    /**
     * ADR-0048 point 3/5: `identity.verify-email` and `identity.password-
     * reset` carry no topic — contractual, un-mutable, the suppression list
     * is the only gate — `identity.welcome` and `identity.email-missing`
     * declare one each (`registerMessageTopics()` below). #648's two
     * address-change keys, `identity.verify-email-change` and
     * `identity.email-changed`, are contractual too, and so is #748's
     * `identity.email-changed-old-address`.
     */
    protected function registerMessageTemplates(): void
    {
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.verify-email',
            subjects: [
                'de' => 'Bitte bestätige deine E-Mail-Adresse',
                'en' => 'Please confirm your email address',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Bitte bestätige deine E-Mail-Adresse, um dein Konto zu
                    aktivieren: <a href="{{ $verifyUrl }}">E-Mail-Adresse bestätigen</a>.</p>
                    <p>Der Link ist {{ $validMinutes }} Minuten gültig.</p>
                    <p>Falls du kein Konto angelegt hast, ignoriere diese
                    Nachricht.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Please confirm your email address to activate your account:
                    <a href="{{ $verifyUrl }}">Confirm email address</a>.</p>
                    <p>The link is valid for {{ $validMinutes }} minutes.</p>
                    <p>If you did not create an account, please ignore this
                    message.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: ['verifyUrl' => 'https://example.test/verify/abc123', 'validMinutes' => 60],
        ));

        // #648: the link for a CHANGED address, on an account that has had a
        // confirmed one before (`AuthMailer::sendVerification()` picks the
        // key). Its own key rather than an `@if` in the one above, so a
        // brand's override of either stays branch-free. Contractual and
        // urgent like the sign-up link. Worded without "you changed": the
        // console changes an address on the person's behalf with this mail.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.verify-email-change',
            subjects: [
                'de' => 'Bitte bestätige deine neue E-Mail-Adresse',
                'en' => 'Please confirm your new email address',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Die E-Mail-Adresse deines Kontos bei {{ $brandName }} wurde
                    geändert. Bitte bestätige die neue Adresse:
                    <a href="{{ $verifyUrl }}">Neue E-Mail-Adresse bestätigen</a>.</p>
                    <p>Der Link ist {{ $validMinutes }} Minuten gültig.</p>
                    <p>Falls du diese Änderung nicht veranlasst hast, melde dich
                    bitte bei uns.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>The email address of your account at {{ $brandName }} has
                    been changed. Please confirm the new address:
                    <a href="{{ $verifyUrl }}">Confirm new email address</a>.</p>
                    <p>The link is valid for {{ $validMinutes }} minutes.</p>
                    <p>If you did not ask for this change, please get in touch
                    with us.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: ['verifyUrl' => 'https://example.test/verify/abc123', 'validMinutes' => 60, 'brandName' => 'SXLan'],
        ));

        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.password-reset',
            subjects: [
                'de' => 'Passwort zurücksetzen',
                'en' => 'Reset password',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Du hast angefordert, dein Passwort zurückzusetzen:
                    <a href="{{ $resetUrl }}">Passwort zurücksetzen</a>.</p>
                    <p>Der Link ist {{ $validMinutes }} Minuten gültig.</p>
                    <p>Falls du diese Anfrage nicht gestellt hast, ignoriere
                    diese Nachricht.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>You requested to reset your password:
                    <a href="{{ $resetUrl }}">Reset password</a>.</p>
                    <p>The link is valid for {{ $validMinutes }} minutes.</p>
                    <p>If you did not request this, please ignore this message.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: ['resetUrl' => 'https://example.test/reset/abc123', 'validMinutes' => 60],
        ));

        // ADR-0016/#18: sent to the *existing* account, never to whoever
        // submitted the form — the requester sees the same response a fresh
        // registration gets (`AccountRegistrationController`,
        // `Fortify\CreateNewUser`, `Actions\CompleteSocialSignup`). No
        // topic, like the two above: security-relevant, not something a
        // preference can turn off.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.registration-attempt',
            subjects: [
                'de' => 'Registrierungsversuch mit deiner E-Mail-Adresse',
                'en' => 'Someone tried to register with your email address',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Jemand hat soeben versucht, mit dieser E-Mail-Adresse ein
                    neues Konto anzulegen — du hast bei uns aber bereits eines.</p>
                    <p>Warst du das und hast dein Passwort vergessen, kannst du
                    es hier zurücksetzen: <a href="{{ $resetUrl }}">Passwort
                    zurücksetzen</a>.</p>
                    <p>Warst du es nicht, musst du nichts tun: Dein Konto ist
                    unverändert, und es wurde kein neues Konto angelegt.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Somebody just tried to create a new account using this
                    email address, but you already have one with us.</p>
                    <p>If that was you and you have forgotten your password,
                    you can reset it here: <a href="{{ $resetUrl }}">Reset
                    password</a>.</p>
                    <p>If it was not you, no action is needed — your account
                    is unaffected, and no new account was created.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: ['resetUrl' => 'https://example.test/forgot-password'],
        ));

        // #81: two keys, not one branching on which side of the merge the
        // reader is — `.ai/rules/app-modules-src.md` prefers that shape, the
        // same call `commerce.invoice-issued`/`commerce.invoice-paid` made.
        // Neither carries a topic: like `identity.registration-attempt`, an
        // account-security notice is not something a preference can suppress.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.account-merged-survivor',
            subjects: [
                'de' => 'Deine Konten wurden zusammengeführt',
                'en' => 'Your accounts have been merged',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Ein Administrator hat das Konto mit der E-Mail-Adresse
                    {{ $otherEmail }} mit diesem Konto zusammengeführt, weil
                    beide dir gehören.</p>
                    <p>Du kannst dich weiterhin genau wie bisher bei diesem
                    Konto einloggen — mit Passwort oder über Steam, je nachdem,
                    was vorher mit welchem Konto verbunden war.</p>
                    <p>War das nicht auf deine Anfrage hin, wende dich
                    bitte umgehend an den Support.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>An administrator merged the account at
                    {{ $otherEmail }} into this one, because both belonged to
                    you.</p>
                    <p>You can keep signing in to this account exactly as
                    before — by password or through Steam, whichever was
                    connected to which account.</p>
                    <p>If you did not ask for this, please contact support
                    right away.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: ['otherEmail' => 'old-account@example.test'],
        ));

        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.account-merged-closed',
            subjects: [
                'de' => 'Dieses Konto wurde zusammengeführt',
                'en' => 'This account has been merged',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Ein Administrator hat dieses Konto mit dem Konto
                    {{ $survivorEmail }} zusammengeführt, weil beide dir
                    gehören. Einloggen mit diesem Konto ist ab sofort
                    nicht mehr möglich — logge dich stattdessen bei
                    {{ $survivorEmail }} ein.</p>
                    <p>War das nicht auf deine Anfrage hin, wende dich
                    bitte umgehend an den Support.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>An administrator merged this account into the account
                    at {{ $survivorEmail }}, because both belonged to you.
                    Signing in with this account no longer works — sign in
                    at {{ $survivorEmail }} instead.</p>
                    <p>If you did not ask for this, please contact support
                    right away.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: ['survivorEmail' => 'kept-account@example.test'],
        ));

        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.welcome',
            subjects: [
                'de' => 'Willkommen bei {{ $brandName }}',
                'en' => 'Welcome to {{ $brandName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Willkommen bei {{ $brandName }}!</p>
                    <p>Dein Konto ist bestätigt.</p>
                    <p>Hier geht es zur Startseite: <a href="{{ $homeUrl }}">{{ $brandName }}</a>.</p>
                    @if ($shopUrl)
                    <p>Im Shop findest du unser aktuelles Angebot:
                    <a href="{{ $shopUrl }}">Zum Shop</a>.</p>
                    @endif
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Welcome to {{ $brandName }}!</p>
                    <p>Your account is confirmed.</p>
                    <p>Here is the homepage: <a href="{{ $homeUrl }}">{{ $brandName }}</a>.</p>
                    @if ($shopUrl)
                    <p>Check out our shop for what is on offer:
                    <a href="{{ $shopUrl }}">Go to the shop</a>.</p>
                    @endif
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'brandName' => 'SXLan',
                'homeUrl' => 'https://example.test/',
                'shopUrl' => 'https://example.test/shop',
            ],
        ));

        // #648: what follows the confirmation of a changed address instead of
        // the welcome above (`Listeners\SendWelcomeOnVerified` decides). No
        // topic: that an account's address changed is not something a
        // preference may hide.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.email-changed',
            subjects: [
                'de' => 'Deine neue E-Mail-Adresse ist bestätigt',
                'en' => 'Your new email address is confirmed',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Deine E-Mail-Adresse für dein Konto bei {{ $brandName }} ist
                    jetzt {{ $email }}. Ab sofort erreichen dich alle Nachrichten
                    unter dieser Adresse.</p>
                    @if ($settingsUrl)
                    <p>Deine Kontodaten findest du jederzeit in den
                    <a href="{{ $settingsUrl }}">Profileinstellungen</a>.</p>
                    @endif
                    BLADE,
                'en' => <<<'BLADE'
                    <p>The email address for your account at {{ $brandName }} is
                    now {{ $email }}. From now on, all messages reach you at this
                    address.</p>
                    @if ($settingsUrl)
                    <p>You can review your account details at any time in your
                    <a href="{{ $settingsUrl }}">profile settings</a>.</p>
                    @endif
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'brandName' => 'SXLan',
                'email' => 'new-address@example.test',
                'settingsUrl' => 'https://example.test/settings/profile',
            ],
        ));

        // #748 (D-V1-16): the notice to the address an account LOST, whenever
        // somebody other than the account holder changed it (console or
        // token), also when the new one is marked verified. Contractual like
        // its siblings: no topic, so no preference hides it. The new address
        // is masked, nobody is named, and there is no link that reverses the
        // change: the person writes to the brand, who can check it.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.email-changed-old-address',
            subjects: [
                'de' => 'Die E-Mail-Adresse deines Kontos wurde geändert',
                'en' => 'The email address of your account was changed',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Die E-Mail-Adresse deines Kontos bei {{ $brandName }} wurde
                    geändert. Sie lautet jetzt {{ $newEmailMasked }}. Diese
                    Nachricht geht noch an die bisherige Adresse, künftige
                    Nachrichten erreichen dich unter der neuen.</p>
                    <p>Falls du diese Änderung nicht erwartet hast, melde dich
                    bitte bei uns.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>The email address of your account at {{ $brandName }} was
                    changed. It is now {{ $newEmailMasked }}. This message still
                    goes to your previous address; future messages will reach you
                    at the new one.</p>
                    <p>If you did not expect this change, please get in touch
                    with us.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'brandName' => 'SXLan',
                'newEmailMasked' => 'ne***@example.test',
            ],
        ));

        // #293: the in-app nudge an account on a placeholder address finds in
        // its inbox. In-app only — there is no address to mail — and never
        // suppressible, since the account's ability to be reached at all is
        // what it is about. `InAppChannel` lifts `url` from the payload.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.email-missing',
            subjects: [
                'de' => 'Bitte E-Mail-Adresse festlegen',
                'en' => 'Please set your email address',
            ],
            // The inbox shows the body as plain text and makes the whole
            // row the link (`notifications/Index.vue`), so no anchor here.
            bodies: [
                'de' => '<p>Dein Konto wurde ohne E-Mail-Adresse übernommen. Bitte lege eine fest, damit wir dich erreichen können und du dein Konto bei Bedarf wiederherstellen kannst. Bis dahin bleiben Bestellungen und Einstellungen gesperrt.</p>',
                'en' => '<p>Your account was carried over without an email address. Please set one so we can reach you and you can recover your account if you ever need to. Until then, orders and settings stay locked.</p>',
            ],
            defaultLocale: 'en',
            sample: ['url' => 'https://example.test/email/verify'],
        ));

        // #529: the in-app notice an account finds when its address stopped
        // arriving. In-app only (a mail would go to the dead address), never
        // suppressible, sent once per transition by `MarkEmailUndeliverable`.
        // The inbox shows the body as plain text and makes the whole row the
        // link, so no anchor here.
        $this->app->make(TemplateRegistry::class)->register(new MessageTemplate(
            key: 'identity.email-undeliverable',
            subjects: [
                'de' => 'Deine E-Mail-Adresse ist nicht erreichbar',
                'en' => 'Your email address cannot be reached',
            ],
            bodies: [
                'de' => '<p>E-Mails an deine Adresse kommen nicht mehr an. Bitte hinterlege eine neue, damit du Tickets, Rechnungen und Passwort-Links bekommst.</p>',
                'en' => '<p>Emails to your address no longer arrive. Please set a new one so you receive your tickets, invoices and password links.</p>',
            ],
            defaultLocale: 'en',
            sample: ['url' => 'https://example.test/email/verify'],
        ));
    }

    protected function registerMessageTopics(): void
    {
        $this->app->make(TopicRegistry::class)->register(new Topic(
            key: 'identity.welcome',
            label: 'Welcome and onboarding',
            defaultChannels: [Channel::Mail],
            suppressible: true,
        ));

        $this->app->make(TopicRegistry::class)->register(new Topic(
            key: 'identity.email-missing',
            label: 'Account needs an email address',
            defaultChannels: [Channel::InApp],
            suppressible: false,
        ));

        $this->app->make(TopicRegistry::class)->register(new Topic(
            key: 'identity.email-undeliverable',
            label: 'Email address no longer arrives',
            defaultChannels: [Channel::InApp],
            suppressible: false,
        ));
    }

    /**
     * D-MCP-05 (ADR-0096): this module's `/v1` endpoints as MCP tools. Each line
     * is a decision about one endpoint — its name, and whether calling it is
     * destructive or idempotent (the hints a client shows its user).
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_imported_accounts', 'identity', 'api.v1.imports.accounts.index', 'List imported accounts', personalData: true),
            new McpToolSpec('import_accounts', 'identity', 'api.v1.imports.accounts.store', 'Import accounts', null, true, true),
            new McpToolSpec('set_imported_account_roles', 'identity', 'api.v1.imports.accounts.roles', 'Set the roles of an imported account', null, true, true),
            new McpToolSpec('link_imported_account_social_identity', 'identity', 'api.v1.imports.accounts.social', 'Link a social identity to an imported account', null, true, true),
            // #742: accounts. Lock and unlock are API only (below).
            new McpToolSpec('list_users', 'identity', 'api.v1.users.index', 'List the accounts of the operator', personalData: true),
            new McpToolSpec('get_user', 'identity', 'api.v1.users.show', 'Show one account', personalData: true),
            new McpToolSpec('mark_user_email_undeliverable', 'identity', 'api.v1.users.undeliverable.mark', 'Mark an account\'s address as no longer receiving mail', 'Needs a reason; the person is asked for a new address at their next sign-in.', true, true),
            new McpToolSpec('clear_user_email_undeliverable', 'identity', 'api.v1.users.undeliverable.clear', 'Lift the undeliverable mark of an account\'s address', 'The address stays unverified.', false, true),
        );

        $tools->exempt('api.v1.users.lock', 'Locking takes a person out of the whole instance; profile blocking, which is weaker, is API only too: by decision (#742).');
        $tools->exempt('api.v1.users.unlock', 'The counterpart of locking an account, API only by the same decision (#742).');
        $tools->exempt('api.v1.users.email.update', 'Changing an address and marking it verified is the first step of taking an account over: API only, by decision (#742).');
        $tools->exempt('api.v1.console-sso.mappings.show', 'The console sign-in mapping hands out access: API only, by decision (#742).');
        $tools->exempt('api.v1.console-sso.mappings.update', 'A mapping gives roles to whoever signs in with a group: API only, by decision (#742).');
    }
}
