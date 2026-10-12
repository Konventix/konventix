<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\CspReportController;
use App\Observability\QueryLogging;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // CSP violation reports (#399): a LAN event is one NAT address, so the
        // blocks of the enforced policy get their own, generous bucket and the
        // Report-Only measurements a small one that cannot starve it.
        RateLimiter::for('csp-report', fn (Request $request): Limit => CspReportController::bucket($request) === 'report'
            ? Limit::perMinute(30)->by('csp-report:report:'.$request->ip())
            : Limit::perMinute(300)->by('csp-report:enforce:'.$request->ip()));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        /*
         * ADR-0010: strictness on in non-production from the first commit.
         * LanCore had this nowhere and N+1s reached production unnoticed. Fix
         * the lazy load; never disable this to make a page work.
         */
        Model::shouldBeStrict(! app()->isProduction());

        // Production logs slow queries and lazy loads instead (0.24.0); off by default.
        QueryLogging::register($this->app);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
