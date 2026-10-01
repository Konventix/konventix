<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Providers;

use Illuminate\Support\Facades\Auth;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Extensibility\Auth\ApiTokenGuard;
use Konventix\Extensibility\Gdpr\ExtensibilityGdprHandler;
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
