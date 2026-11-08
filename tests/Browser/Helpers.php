<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Enums\Device;
use Pest\Browser\Playwright\Context;
use Pest\Browser\Playwright\InitScript;
use Pest\Browser\Playwright\Playwright;
use Pest\Browser\ServerManager;
use Tests\Browser\Support\ForgetScopedInstances;

/**
 * The address the in-process application server answers on for `$host`.
 *
 * pest-plugin-browser serves the app on 127.0.0.1:<random port>; Konventix
 * resolves the brand (or the operator console) from the Host header
 * (ADR-0001, ADR-0029), so a page must be opened under the host the seed gave
 * it. Chromium resolves every `*.localhost` name to the loopback address, so
 * `http://admin.localhost:<port>/` reaches the same server with the right
 * Host header and needs no hosts file.
 */
function browserUrl(string $path = '/', string $host = 'localhost'): string
{
    browserPrepareServer();

    $port = ServerManager::instance()->http()->port;

    return "http://{$host}:{$port}/".ltrim($path, '/');
}

/**
 * Like `visit()`, plus a recorder for what the plugin does not see: the
 * plugin's init script collects `console.log` and `window` error events
 * only, so a `console.error`, a rejected promise nobody caught, or a script
 * or stylesheet that failed to load would pass `assertNoJavaScriptErrors()`.
 * This builds the same context `visit()` does with the extra recorder added.
 * `$context` hands it back for a caller that opens many pages and has to close
 * each one's context, or the browser grows with every page it was shown.
 * `$device` is the screen the page is opened on (the phone walk, #755),
 * `$contextOverrides` anything about it to change (the walk takes its
 * screenshots at one pixel per point).
 *
 * @param  array<string, mixed>  $contextOverrides
 */
function browserOpen(string $url, ?Context &$context = null, Device $device = Device::DESKTOP, array $contextOverrides = []): AwaitableWebpage
{
    $browser = Playwright::browser(Playwright::defaultBrowserType())->launch();

    $context = $browser->newContext([
        'locale' => 'en-US',
        'timezoneId' => 'UTC',
        'colorScheme' => Playwright::defaultColorScheme()->value,
        ...$device->context(),
        ...$contextOverrides,
    ]);

    $context->addInitScript(InitScript::get().<<<'JS'

        window.__pestBrowser.consoleErrors = [];
        for (const level of ['error', 'warn']) {
            const original = console[level];
            console[level] = function (...args) {
                window.__pestBrowser.consoleErrors.push(level + ': ' + args.map((arg) => String(arg)).join(' '));
                original.apply(console, args);
            };
        }
        window.addEventListener('unhandledrejection', (e) => {
            window.__pestBrowser.consoleErrors.push('unhandled rejection: ' + String(e.reason));
        });
        // Capture phase: a failed <script> or <link> does not bubble. Images
        // are left out on purpose: the seed's media sit on a faked disk the
        // in-process server cannot serve, so every seeded picture "fails".
        window.addEventListener('error', (e) => {
            const target = e.target;
            if (target && ['SCRIPT', 'LINK'].includes(target.tagName)) {
                window.__pestBrowser.consoleErrors.push('failed to load: ' + (target.src || target.href));
            }
        }, true);
        JS);

    return new AwaitableWebpage($context->newPage()->goto($url, []), $url);
}

/**
 * Undoes what the plugin does to URL generation and gives the app the
 * per-request reset it relies on, once per test (the plugin bootstraps its
 * server per test, so this runs again after that).
 *
 * The plugin pins the URL generator's origin and asset origin to its own
 * `127.0.0.1:<port>`. With brands told apart by Host header that breaks both
 * ways: assets would load cross-origin from the loopback address, and a
 * redirect would leave the brand's host for one that resolves to no brand.
 * Left unset, both follow the request's own host, as in production.
 */
function browserPrepareServer(): void
{
    static $preparedFor = null;

    $url = app('url');

    if ($preparedFor === $url) {
        return;
    }

    $url->useOrigin(null);
    $url->useAssetOrigin(null);

    app(Kernel::class)->prependMiddleware(ForgetScopedInstances::class);

    $preparedFor = $url;
}

/**
 * Re-addresses an absolute URL a `route()` call (or `dryRunUrl()`) produced for
 * a seeded host onto the in-process server, keeping that host.
 */
function browserUrlFrom(string $url): string
{
    $parts = parse_url($url);

    return browserUrl(
        ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : ''),
        $parts['host'] ?? 'localhost',
    );
}

/**
 * What is wrong with the page at `$url`, as readable lines; empty when it is
 * clean. Opens it, waits for the network to settle, runs `$drive` when the
 * page is one the browser has to click its way to, and collects the plugin's
 * JavaScript errors and the recorder's console errors, rejected promises and
 * failed asset loads.
 *
 * @return list<string>
 */
function browserProblems(string $url, ?Closure $drive = null): array
{
    $page = browserOpen($url, $context);
    $page->waitForEvent('networkidle');

    if ($drive !== null) {
        $drive($page);
        $page->waitForEvent('networkidle');
    }

    $problems = browserCollectProblems($page);

    $context->close();

    return $problems;
}

/**
 * What the plugin and the recorder have collected on `$page` so far, as
 * readable lines (see `browserProblems()`).
 *
 * @return list<string>
 */
function browserCollectProblems(AwaitableWebpage $page): array
{
    return [
        ...array_map(
            fn (array $error): string => 'JavaScript error: '.$error['message'],
            $page->page()->javaScriptErrors(),
        ),
        ...array_map(
            fn (string $line): string => 'console: '.$line,
            (array) $page->page()->evaluate('window.__pestBrowser.consoleErrors || []'),
        ),
    ];
}

/**
 * Presses the button called `$name` — by its accessible name, exactly, the
 * way a screen reader user would find it. `click()`/`press()` match text and
 * would miss a button that is only labelled (an icon button's `aria-label`).
 */
function browserPress(AwaitableWebpage $page, string $name): void
{
    $page->page()->getByRole('button', ['name' => $name, 'exact' => true])->click();
}

/**
 * Follows the link called `$name` (accessible name, exactly).
 */
function browserFollow(AwaitableWebpage $page, string $name): void
{
    $page->page()->getByRole('link', ['name' => $name, 'exact' => true])->click();
}

/**
 * Ticks the checkbox called `$name`. The UI library renders it as a button
 * with `role="checkbox"`, which `check()` (a native input) does not find.
 */
function browserTick(AwaitableWebpage $page, string $name): void
{
    $page->page()->getByRole('checkbox', ['name' => $name, 'exact' => true])->click();
}
