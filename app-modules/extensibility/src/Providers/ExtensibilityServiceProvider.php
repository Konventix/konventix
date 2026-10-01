<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Providers;

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Extensibility\Auth\ApiTokenGuard;
use Konventix\Extensibility\Gdpr\ExtensibilityGdprHandler;
use Konventix\Extensibility\Http\Middleware\AuthenticateApiToken;
use Konventix\Extensibility\Http\Middleware\EnsureApiEnabled;
use Konventix\Extensibility\Http\Middleware\EnsureJson;
use Konventix\Extensibility\Http\Middleware\ResolveApiBrand;
use Konventix\Extensibility\Http\Middleware\ResolveApiHost;
use Konventix\Platform\Http\Middleware\NoStoreResponses;
use Konventix\Platform\Http\Middleware\ResolveConsoleScope;
use Konventix\Platform\Modules\ModuleServiceProvider;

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
        // Registered before parent::boot(): that mounts routes/api/v1, which
        // names this group.
        Route::middlewareGroup('api-v1', [
            NoStoreResponses::class,
            ResolveApiHost::class,
            EnsureJson::class,
            AuthenticateApiToken::class,
            EnsureApiEnabled::class,
            ResolveConsoleScope::class,
            ResolveApiBrand::class,
            'throttle:60,1', // Task 9 replaces this with throttle:api-token.
            SubstituteBindings::class,
        ]);

        parent::boot();

        Auth::extend('konventix-api-token', fn () => new ApiTokenGuard);
    }

    /**
     * Tokens survive their issuer; erasure forgets who issued them.
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new ExtensibilityGdprHandler);
    }
}
