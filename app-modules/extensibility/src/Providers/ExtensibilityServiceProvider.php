<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Providers;

use Illuminate\Cache\RateLimiting\Limit;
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
use Konventix\Extensibility\Gdpr\ExtensibilityGdprHandler;
use Konventix\Extensibility\Http\Middleware\AddRateLimitHeaders;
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
use Konventix\Extensibility\Listeners\ReportApiTokensOnAccountsMerged;
use Konventix\Extensibility\Mcp\McpPrincipal;
use Konventix\Extensibility\Mcp\McpTokenVerifier;
use Konventix\Extensibility\Mcp\RejectingTokenVerifier;
use Konventix\Extensibility\Metrics\ExtensibilityMetrics;
use Konventix\Extensibility\Queries\ApiTokensQuery;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Http\Middleware\NoStoreResponses;
use Konventix\Platform\Http\Middleware\ResolveConsoleScope;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;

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

        Auth::extend('konventix-api-token', fn () => new ApiTokenGuard);
        Auth::extend('konventix-mcp', fn () => new McpGuard);

        $this->commands([GenerateOpenApiCommand::class]);

        $this->app->make(MetricCatalog::class)->register(...ExtensibilityMetrics::definitions());
    }

    /**
     * The MCP host's routes (ADR-0096) sit beside the module's others, under
     * their own group: host, operator and switch first, never `web`.
     */
    protected function registerRoutes(): void
    {
        parent::registerRoutes();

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

    protected function registerBindings(): void
    {
        $this->app->bindIf(McpTokenVerifier::class, RejectingTokenVerifier::class);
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
    }
}
