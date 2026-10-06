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
use Konventix\Extensibility\Console\GenerateOpenApiCommand;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Gdpr\ExtensibilityGdprHandler;
use Konventix\Extensibility\Http\Middleware\AddRateLimitHeaders;
use Konventix\Extensibility\Http\Middleware\AuthenticateApiToken;
use Konventix\Extensibility\Http\Middleware\DryRun;
use Konventix\Extensibility\Http\Middleware\EnsureApiEnabled;
use Konventix\Extensibility\Http\Middleware\EnsureJson;
use Konventix\Extensibility\Http\Middleware\IdempotencyKey;
use Konventix\Extensibility\Http\Middleware\ImportRequest;
use Konventix\Extensibility\Http\Middleware\ResolveApiBrand;
use Konventix\Extensibility\Http\Middleware\ResolveApiHost;
use Konventix\Extensibility\Listeners\ReportApiTokensOnAccountsMerged;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Http\Middleware\NoStoreResponses;
use Konventix\Platform\Http\Middleware\ResolveConsoleScope;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;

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

        RateLimiter::for('api-token', fn (Request $request) => Limit::perMinute((int) config('extensibility.api.per_minute'))
            ->by('api-token:'.($request->user('api')?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('api-import', fn (Request $request) => Limit::perMinute((int) config('extensibility.api.import_per_minute'))
            ->by('api-import:'.($request->user('api')?->getAuthIdentifier() ?? $request->ip())));

        parent::boot();

        Auth::extend('konventix-api-token', fn () => new ApiTokenGuard);

        $this->commands([GenerateOpenApiCommand::class]);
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
                permission: Permission::ManageApiTokens->value,
                area: NavigationItem::AREA_ADMIN,
                // The operator's tokens, not a brand's (ADR-0073): the
                // console's module gate (#420) must not hide the entry.
                operatorLevel: true,
            ),
        );
    }
}
