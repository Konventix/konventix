<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Providers;

use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Extensibility\Auth\ApiTokenGuard;
use Konventix\Extensibility\Auth\McpGuard;
use Konventix\Extensibility\Console\GenerateOpenApiCommand;
use Konventix\Extensibility\Console\PruneMcpClientsCommand;
use Konventix\Extensibility\Events\McpTokenIssued;
use Konventix\Extensibility\Gdpr\ExtensibilityGdprHandler;
use Konventix\Extensibility\Http\Middleware\AddRateLimitHeaders;
use Konventix\Extensibility\Http\Middleware\AuditPersonalDataRead;
use Konventix\Extensibility\Http\Middleware\AuthenticateApiToken;
use Konventix\Extensibility\Http\Middleware\AuthenticateMcpToken;
use Konventix\Extensibility\Http\Middleware\DryRun;
use Konventix\Extensibility\Http\Middleware\EnsureApiEnabled;
use Konventix\Extensibility\Http\Middleware\EnsureJson;
use Konventix\Extensibility\Http\Middleware\EnsureMcpEnabled;
use Konventix\Extensibility\Http\Middleware\EnsureMcpPrincipal;
use Konventix\Extensibility\Http\Middleware\IdempotencyKey;
use Konventix\Extensibility\Http\Middleware\ImportRequest;
use Konventix\Extensibility\Http\Middleware\ResolveApiBrand;
use Konventix\Extensibility\Http\Middleware\ResolveApiHost;
use Konventix\Extensibility\Http\Middleware\ResolveMcpHost;
use Konventix\Extensibility\Http\Middleware\ResolveMcpScope;
use Konventix\Extensibility\Listeners\MoveExtensibilityDataOnAccountsMerged;
use Konventix\Extensibility\Listeners\ReportApiTokensOnAccountsMerged;
use Konventix\Extensibility\Listeners\RevokeMcpGrantsOnCredentialsChanged;
use Konventix\Extensibility\Mcp\McpPrincipal;
use Konventix\Extensibility\Mcp\McpTokenVerifier;
use Konventix\Extensibility\Metrics\ExtensibilityMetrics;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Extensibility\Money\ApiTokenMoneyLimit;
use Konventix\Extensibility\OAuth\Bridge\GrantAwareAccessTokenRepository;
use Konventix\Extensibility\OAuth\Bridge\GuardedAuthCodeRepository;
use Konventix\Extensibility\OAuth\Bridge\GuardedRefreshTokenRepository;
use Konventix\Extensibility\OAuth\GrantContext;
use Konventix\Extensibility\OAuth\McpOAuth;
use Konventix\Extensibility\OAuth\PassportTokenVerifier;
use Konventix\Extensibility\Queries\ApiTokensQuery;
use Konventix\Extensibility\Queries\McpClientsQuery;
use Konventix\Extensibility\Queries\MyMcpGrantsQuery;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\UserCredentialsChanged;
use Konventix\Platform\Http\Middleware\EnsureOperatorHost;
use Konventix\Platform\Http\Middleware\NoStoreResponses;
use Konventix\Platform\Http\Middleware\ResolveConsoleScope;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Money\MoneyLimit;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Operators\OperatorContext;
use Laravel\Passport\Bridge;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class ExtensibilityServiceProvider extends ModuleServiceProvider
{
    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'extensibility';
    }

    public function boot(): void
    {
        Route::middlewareGroup('api-v1', [
            NoStoreResponses::class,
            ResolveApiHost::class,
            EnsureJson::class,
            AuthenticateApiToken::class,
            EnsureApiEnabled::class,
            ResolveConsoleScope::class,
            ResolveApiBrand::class,
            DryRun::class,
            AuditPersonalDataRead::class,
            AddRateLimitHeaders::class,
            'throttle:api-token',
            IdempotencyKey::class,
            SubstituteBindings::class,
        ]);

        Route::middlewareGroup('api-import', [ImportRequest::class, 'throttle:api-import']);

        // ADR-0096: MCP is a second way into the same endpoints. The host stack replaces
        // `api-v1` by `mcp-v1` for a tool call (EndpointCaller); the route's own middleware
        // still applies, so the import limiter keys on the person when one is calling.
        RateLimiter::for('api-token', fn (Request $request) => Limit::perMinute((int) config('extensibility.api.per_minute'))
            ->by('api-token:'.($request->user('api')?->getAuthIdentifier() ?? $request->ip())));
        // A file upload (10 MB each) is far heavier than a call: its own, much lower ceiling per token.
        RateLimiter::for('api-upload', fn (Request $request) => Limit::perMinute((int) config('extensibility.api.upload_per_minute'))
            ->by('api-upload:'.($request->user('api')?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('api-import', fn (Request $request) => Limit::perMinute((int) config('extensibility.api.import_per_minute'))
            ->by('api-import:'.($request->user('api')?->getAuthIdentifier() ?? $this->mcpKey($request) ?? $request->ip())));

        // The host, operator and switch for every MCP and OAuth route; then, for the protocol
        // endpoint, the access token and a ceiling per person and client.
        Route::middlewareGroup('mcp-host', [NoStoreResponses::class, ResolveMcpHost::class, EnsureMcpEnabled::class]);
        Route::middlewareGroup('mcp-api', [AuthenticateMcpToken::class, 'throttle:mcp-requests']);
        Route::middlewareGroup('mcp-v1', [
            EnsureMcpPrincipal::class,
            ResolveMcpScope::class,
            ResolveApiBrand::class,
            DryRun::class,
            IdempotencyKey::class,
            SubstituteBindings::class,
        ]);

        RateLimiter::for('mcp-requests', fn (Request $request) => Limit::perMinute((int) config('extensibility.mcp.requests_per_minute'))
            ->by('mcp-requests:'.($this->mcpKey($request) ?? $request->ip())));

        parent::boot();

        // Short-lived access tokens, rotated refresh tokens (D-MCP-02, ADR-0096): numbers are configuration.
        Passport::useClientModel(McpClient::class);
        Passport::tokensCan([McpOAuth::SCOPE => 'Use Konventix with your own rights']);
        Passport::setDefaultScope(McpOAuth::SCOPE);
        Passport::tokensExpireIn(CarbonInterval::minutes((int) config('extensibility.mcp.access_token_minutes')));
        Passport::refreshTokensExpireIn(CarbonInterval::days((int) config('extensibility.mcp.refresh_token_days')));
        Passport::$revokeRefreshTokenAfterUse = true;

        RateLimiter::for('mcp-register', fn (Request $request) => Limit::perHour((int) config('extensibility.mcp.registrations_per_hour'))->by('mcp-register:'.$request->ip()));
        // Review item 4: many addresses together cannot fill the registration table either.
        RateLimiter::for('mcp-register-operator', fn () => Limit::perHour((int) config('extensibility.mcp.registrations_per_hour_operator'))
            ->by('mcp-register-operator:'.(app(OperatorContext::class)->current()?->getKey() ?? 'none')));
        RateLimiter::for('mcp-token', fn (Request $request) => Limit::perMinute((int) config('extensibility.mcp.token_per_minute'))->by('mcp-token:'.$request->ip()));
        RateLimiter::for('mcp-authorize', fn (Request $request) => Limit::perMinute((int) config('extensibility.mcp.authorize_per_minute'))->by('mcp-authorize:'.$request->ip()));

        Auth::extend('konventix-api-token', fn () => new ApiTokenGuard);
        Auth::extend('konventix-mcp', fn () => new McpGuard);

        $this->commands([GenerateOpenApiCommand::class, PruneMcpClientsCommand::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneMcpClientsCommand::class)->hourlyAt(10);
        });

        $this->app->make(MetricCatalog::class)->register(...ExtensibilityMetrics::definitions());
    }

    /**
     * The MCP host's routes (ADR-0096) sit beside the module's others, under
     * their own group: host, operator and switch first, never `web`.
     */
    protected function registerRoutes(): void
    {
        parent::registerRoutes();

        $consent = $this->modulePath('routes/oauth');

        if ($consent !== null && is_dir($consent)) {
            Route::middleware(['web', EnsureOperatorHost::class, 'auth', 'verified'])->group($consent.'/consent.php');
        }

        $directory = $this->modulePath('routes/mcp');

        if ($directory === null || ! is_dir($directory)) {
            return;
        }

        $files = glob($directory.'/*.php') ?: [];
        sort($files);

        Route::middleware(['mcp-host'])->group(function () use ($files): void {
            foreach ($files as $file) {
                require $file;
            }
        });
    }

    /**
     * `api.v1.openapi` has no tool on purpose: the tool list itself is that
     * description (every schema is generated from it), and the document is
     * larger than a tool answer may be. `api.v1.me` describes an API token,
     * so its tool is the person's own view (`WhoAmITool`).
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(new McpToolSpec('whoami', 'extensibility', 'api.v1.me', 'Show who you are', 'Shows the person this client acts for and the roles and capabilities their calls are checked against', capabilities: []));
        $tools->exempt('api.v1.openapi', 'The tool list is the description: every tool schema is generated from it, and the document (400 KB) exceeds a tool answer.');
    }

    protected function registerBindings(): void
    {
        // ADR-0096: Passport is the OAuth server's engine, but Konventix owns the routes
        // (host-bound, on the MCP host), the tables (ULID users, operator-bound clients)
        // and the consent screen, so Passport's own routes and migrations stay off.
        // Called here, in register(): Passport's provider reads this flag in boot().
        Passport::ignoreRoutes();

        $this->app->bind(McpTokenVerifier::class, PassportTokenVerifier::class);

        // #743: the per-token money limit Commerce asks through Platform's contract.
        $this->app->bind(MoneyLimit::class, ApiTokenMoneyLimit::class);

        // Replay detection, the absolute grant lifetime, the real code lifetime (review items 2, L2).
        $this->app->scoped(GrantContext::class);
        $this->app->bind(Bridge\AccessTokenRepository::class, GrantAwareAccessTokenRepository::class);
        $this->app->bind(Bridge\RefreshTokenRepository::class, GuardedRefreshTokenRepository::class);
        $this->app->bind(Bridge\AuthCodeRepository::class, GuardedAuthCodeRepository::class);
    }

    /** The person and client behind an authenticated MCP request, for per-caller limits. */
    private function mcpKey(Request $request): ?string
    {
        $principal = $request->attributes->get(AuthenticateMcpToken::PRINCIPAL);

        return $principal instanceof McpPrincipal ? $principal->userId().':'.$principal->clientId : null;
    }

    /**
     * Tokens survive their issuer; erasure forgets who issued them.
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new ExtensibilityGdprHandler);
    }

    protected function registerListeners(): void
    {
        // #285: list the closed account's live API tokens in the merge report. Ungated.
        Event::listen(AccountsMerged::class, ReportApiTokensOnAccountsMerged::class);
        // ADR-0096: the closed account's MCP grants are revoked, not moved.
        Event::listen(AccountsMerged::class, MoveExtensibilityDataOnAccountsMerged::class);
        // ADR-0096 (L4): a changed or reset password, or "log out other sessions", ends the person's MCP grants.
        Event::listen(UserCredentialsChanged::class, RevokeMcpGrantsOnCredentialsChanged::class);
        // Review item 6: every access token issued is recorded, beside the consent and the registration.
        Event::listen(AccessTokenCreated::class, function (AccessTokenCreated $created): void {
            event(new McpTokenIssued((string) $created->userId, (string) $created->clientId, (string) request()->input('grant_type')));
        });
    }

    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'extensibility',
                label: 'API tokens',
                url: '/admin/settings/api-tokens',
                icon: 'key-round',
                order: 17,
                query: ApiTokensQuery::class,
                area: NavigationItem::AREA_ADMIN,
                // The operator's tokens, not a brand's (ADR-0073): the
                // console's module gate (#420) must not hide the entry.
                operatorLevel: true,
            ),
        );
        // ADR-0096: the person's own connected applications (any console user) ...
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'extensibility',
                label: 'Connected applications',
                url: '/admin/settings/connected-apps',
                icon: 'app-window',
                order: 18,
                query: MyMcpGrantsQuery::class,
                area: NavigationItem::AREA_ADMIN,
                operatorLevel: true,
            ),
        );

        // ... and the operator's list of every MCP client.
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'extensibility',
                label: 'MCP clients',
                url: '/admin/settings/mcp-clients',
                icon: 'bot',
                order: 19,
                query: McpClientsQuery::class,
                area: NavigationItem::AREA_ADMIN,
                operatorLevel: true,
            ),
        );
    }
}
