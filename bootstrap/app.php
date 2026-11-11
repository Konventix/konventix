<?php

declare(strict_types=1);

use App\Http\Controllers\CspReportController;
use App\Http\Middleware\AssignCorrelationId;
use App\Http\Middleware\AssignRequestContext;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RecordHttpMetrics;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyHealthSecret;
use App\Observability\CorrelationId;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Extensibility\Http\Problems\ProblemRenderer;
use Konventix\Identity\Http\Middleware\EnsureAccountIsActive;
use Konventix\Identity\Http\Middleware\RedirectMandatoryEmailChange;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandHostResolver;
use Konventix\Platform\Http\Controllers\AltchaChallengeController;
use Konventix\Platform\Http\Middleware\EnsureOperatorHost;
use Konventix\Platform\Http\Middleware\NoStoreResponses;
use Konventix\Platform\Http\Middleware\ResolveBrand;
use Konventix\Platform\Http\Middleware\ResolveBrandLean;
use Konventix\Platform\Http\Middleware\ServeGuestPageCache;
use Konventix\Platform\Http\Middleware\SetRequestLocale;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\OperatorContext;
use Sentry\Laravel\Integration;
use Spatie\Health\Http\Controllers\HealthCheckJsonResultsController;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function (): void {
            // Registered here rather than in routes/web.php because that file
            // is loaded with the `web` group, which ResolveBrand fronts — every
            // route in it 404s on a host that is not a brand or the console.
            // An external monitor reaches this application on whatever internal
            // address the proxy uses, so this endpoint has to survive exactly
            // that, the same way Laravel's own `/up` does.
            //
            // The secret is checked in middleware, and answers 404 when unset.
            Route::get('health-json', HealthCheckJsonResultsController::class)
                ->middleware(VerifyHealthSecret::class)
                ->name('health.json');

            // CSP violation reports (#399). Outside the `web` group on
            // purpose: a browser posts them without a session or a CSRF
            // token, from any brand or console host.
            Route::post('csp-report', CspReportController::class)
                ->middleware('throttle:csp-report')
                ->name('csp.report');

            // The ALTCHA proof-of-work challenge (#770). Outside the `web`
            // group for the same reason: no session or cookie may be minted
            // for a stranger who has only opened the sign-up page.
            Route::get('captcha/challenge', AltchaChallengeController::class)
                ->middleware('throttle:altcha-challenge')
                ->name('captcha.challenge');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Order matters: the correlation ID first, so the metrics middleware
        // and everything after it log under it (ADR-0056, ADR-0059).
        $middleware->prepend([AssignCorrelationId::class, RecordHttpMetrics::class]);

        // The API host serves /v1 only (ADR-0073); global so /up, webhooks
        // and unmatched paths 404 there too.
        $middleware->append(RestrictApiHost::class);

        // The MCP host serves MCP and OAuth only (D-MCP-06), the same way.
        $middleware->append(RestrictMcpHost::class);

        // Security headers on every PHP response, for the same reason the
        // correlation ID is global (#251): the surfaces that need them most —
        // the unauthenticated media route (#252), the PSP webhooks, the
        // health endpoints — are the ones outside the `web` group.
        //
        // Appended, not prepended, and the ordering is load-bearing:
        // `TrustProxies` sits in the global stack below and has to run FIRST,
        // or `$request->isSecure()` reads the raw connection instead of
        // `X-Forwarded-Proto` and HSTS never goes out behind the ingress. The
        // price of appending is that a response produced before this
        // middleware — `ValidatePostSize`'s 413, a `TrustProxies` failure —
        // carries no headers; a rendered exception does, because the router's
        // pipeline renders inside it.
        $middleware->append(SecurityHeaders::class);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'cookie_preferences']);

        // TLS terminates at a reverse proxy that is not part of this
        // application, so the forwarded headers are the only truth about what
        // the visitor actually asked for. `X-Forwarded-Host` matters most:
        // brands are resolved from the request host (ADR-0001), so without it
        // every request resolves the proxy's own hostname — the wrong brand,
        // or a 404. `X-Forwarded-Proto` is what makes `isSecure()` true, and
        // therefore what makes secure session cookies, correctly signed URLs
        // (Admission's entrance tokens, Compliance's export downloads) and
        // ADR-0025's per-brand Reverb origins agree with reality.
        //
        // Which proxies to believe is config, not a literal — see
        // config/trustedproxy.php for why it cannot be an env() call here.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);

        $middleware->web(prepend: [
            // Every web request runs in a brand or 404s (ADR-0001). Wired here
            // rather than in PlatformServiceProvider because the kernel syncs
            // group definitions to the router after providers boot, which
            // would silently drop a boot-time prepend.
            ResolveBrand::class,
        ]);

        $middleware->web(append: [
            // A locked or merged account's live session ends here (#432).
            EnsureAccountIsActive::class,
            // A marked or placeholder account is sent to the address form once
            // per session (#529); needs the session, so after the group's
            // StartSession and next to the account-state check.
            RedirectMandatoryEmailChange::class,
            // Locale before Inertia shares it (ADR-0068).
            SetRequestLocale::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            // Capped: the console pages import ~300 chunks, and the full
            // header outgrew the ingress's 32k proxy-buffer-size (502 on the
            // Competition board). The HTML still preloads every chunk.
            AddLinkHeadersForPreloadedAssets::using(100),
            AssignRequestContext::class,
        ]);

        // The lean group (0.24.2 A1): cookies are decrypted (the waiting-room
        // ticket is an encrypted cookie) but no session, CSRF, Inertia,
        // locale or appearance runs. Modules put stateless JSON polls under
        // `routes/lean/` (ModuleServiceProvider); every answer is no-store.
        $middleware->group('lean', [
            EncryptCookies::class,
            ResolveBrandLean::class,
            NoStoreResponses::class,
        ]);

        // Admin routes 404 on brand hosts BEFORE auth gets to redirect —
        // their existence is nobody's business there (ADR-0029). The priority
        // list names the AuthenticatesRequests CONTRACT, not the concrete
        // Authenticate class — targeting the class appends after it instead.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: EnsureOperatorHost::class,
        );

        // A locked or merged account's session must end before `auth` reads
        // it; without a priority slot the sorter runs `Authenticate` first
        // (#432). The web group above carries it.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: EnsureAccountIsActive::class,
        );

        // The guest page cache (0.24.0 §4b); Platform's provider registers
        // the `guest-page-cache` alias routes opt in with. Its slot here is
        // the design: after ResolveBrand (prepended to the `web` group above and
        // not in the priority list, so the sorter leaves it first), which
        // resolves the brand and names its session cookie; before
        // EncryptCookies, AddQueuedCookiesToResponse and StartSession, so a
        // hit starts no session and runs nothing behind it, and a miss sees
        // every cookie the stack below sets — and can strip them all.
        $middleware->prependToPriorityList(
            before: EncryptCookies::class,
            prepend: ServeGuestPageCache::class,
        );

        // The entrance device API marks every answer `no-store`, including
        // the 429. `throttle` is in the priority list, so route ordering
        // would run it ahead of the group's own middleware and its refusal
        // would skip the header; NoStoreResponses goes before it.
        $middleware->prependToPriorityList(
            before: ThrottleRequests::class,
            prepend: NoStoreResponses::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Sentry reports exceptions with their stack, release and user, so a
        // failure an organiser mentions in passing is findable rather than
        // reproducible-if-lucky. Inert until `SENTRY_LARAVEL_DSN` is set, so
        // development and CI send nothing anywhere.
        Integration::handles($exceptions);

        // ADR-0073: the token API answers RFC 9457, before any renderer that
        // would turn a 403 on an operator context into an Inertia page.
        $exceptions->render(fn (Throwable $e, Request $request) => ProblemRenderer::render($e, $request));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson() || ProblemRenderer::isApiRequest($request),
        );

        // An unknown route 404s in the router before ResolveBrand — and
        // therefore SetRequestLocale — ever run: neither is in the global
        // middleware stack, only prepended/appended to the `web` group,
        // which only runs once a route has matched (#338, #325). Without
        // this the error page renders in config('app.locale') regardless of
        // which brand's host the request named. A render callback that
        // returns null falls through to the framework's own rendering, so
        // this only ever sets the locale as a side effect before that
        // happens; the guard skips it once a brand or operator context is
        // already resolved, so a mid-stack exception keeps whatever
        // SetRequestLocale (which also weighs the signed-in user's own
        // preference) already decided.
        $exceptions->render(function (Throwable $e, Request $request): void {
            if (app(BrandContext::class)->hasBrand() || app(OperatorContext::class)->hasOperator()) {
                return;
            }

            // I1: this hook runs from inside the exception handler itself, so
            // it must never throw — a database outage is exactly when a
            // ResolveBrand failure lands here with no context resolved, and
            // the lookups below would otherwise hit the same failing query a
            // second time and take the whole error page down with it.
            try {
                $host = $request->getHost();
                $hosts = app(BrandHostResolver::class);
                $locales = app(LocaleResolver::class);

                $operator = $hosts->operatorForHost($host);

                if ($operator instanceof Operator) {
                    $locale = $locales->forOperator($operator);
                } else {
                    $brand = $hosts->brandForHost($host);

                    if ($brand === null) {
                        return;
                    }

                    $locale = $locales->forBrand($brand);
                }

                app()->setLocale($locale);
                Carbon::setLocale($locale);
            } catch (Throwable) {
                return;
            }
        });

        // The console's own 403 (#163): a brand-role or role-less account on
        // the admin host gets a page that says what to do, not Laravel's
        // bare error. Brand hosts keep the framework page.
        $exceptions->render(function (Throwable $e, Request $request): ?SymfonyResponse {
            $is403 = $e instanceof AuthorizationException
                || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 403);

            if (! $is403 || ! app(OperatorContext::class)->hasOperator() || $request->expectsJson()) {
                return null;
            }

            $reason = $e instanceof HttpExceptionInterface && $e->getMessage() === 'no-role' ? 'no-role' : 'capability';

            return Inertia::render('admin/Forbidden', ['reason' => $reason])
                ->toResponse($request)
                ->setStatusCode(403);
        });

        // An error answered to an Inertia visit is shown by Inertia as the
        // plain HTML page inside a modal on top of the page the person came
        // from — a dead end with no way to read it (a profile link the viewer
        // may not open answers 404 on purpose, ADR-0051 §7). The standard
        // Inertia pattern: answer those visits with an error *page*. Plain
        // requests keep the HTML views (`errors::*`), JSON/API requests keep
        // their problem responses (they never carry `X-Inertia`), and a
        // debug-mode 500/503 keeps the framework's trace page in local and
        // testing. 419 stays a page too — there is no flash channel to bounce
        // back to — and its text says what to do.
        $exceptions->respond(function (SymfonyResponse $response, Throwable $e, Request $request): SymfonyResponse {
            $status = $response->getStatusCode();

            if (! $request->header('X-Inertia') || ! in_array($status, [403, 404, 419, 500, 503], true)) {
                return $response;
            }

            if (config('app.debug') && in_array($status, [500, 503], true)) {
                return $response;
            }

            $title = match ($status) {
                403 => __('Forbidden'),
                404 => __('Not Found'),
                419 => __('Page Expired'),
                503 => __('Service Unavailable'),
                default => __('Server Error'),
            };
            // The same text the HTML views print: a 403 says its own message
            // when it has one.
            $message = $status === 403 && $e->getMessage() !== ''
                ? __($e->getMessage())
                : $title;

            return Inertia::render('errors/Error', [
                'status' => $status,
                'title' => $title,
                'message' => $message,
                'correlationId' => CorrelationId::current(),
            ])->toResponse($request)->setStatusCode($status);
        });

        // A failed validation flashes the request body into the session as
        // `_old_input` so the form can repopulate. `config/session.php` leaves
        // `SESSION_ENCRYPT` off, so whatever lands there sits in the session
        // store in cleartext — and the settlement console posts PSP secrets
        // through ordinary form fields: Stripe's pair for the whole instance
        // (ADR-0058 point 2, camelCase because it arrives as a Data object) and
        // Mollie's and Unzer's per-brand keys (ADR-0039 point 4), and the
        // sign-in providers' OAuth credentials (ADR-0082, the console's
        // write-only `clientId` / `clientSecret` and the Web API key). A mistyped
        // signing secret beside a perfectly good `sk_live_` must not leave the
        // good one behind. Laravel's own default (`password`,
        // `password_confirmation`, `current_password`) is restated because
        // naming this list replaces it rather than extending it.
        $exceptions->dontFlash([
            'current_password',
            'password',
            'password_confirmation',
            'secretKey',
            'secret_key',
            'webhookSecret',
            'webhook_secret',
            'publishableKey',
            'publishable_key',
            'api_key',
            'apiKey',
            'client_secret',
            'clientSecret',
            'client_id',
            'clientId',
            'private_key',
            // GameOps' write-only connection and manual-server secrets
            // (design §8.3): `password` is already above.
            'webhookHmac',
            'webhook_hmac',
            'token',
            'rconPassword',
            'serverPassword',
            // #562: the brand mail settings' SMTP and bounce-mailbox IMAP
            // passwords (the operator page posts the same nested key).
            'smtpPassword',
            'imapPassword',
            'bounce.imapPassword',
        ]);
    })->create();
