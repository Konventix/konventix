<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Ssr\Gateway;
use Inertia\Ssr\HttpGateway;
use Inertia\Ssr\SsrRenderFailed;
use Konventix\Platform\Frontend\BoundedSsrGateway;

/**
 * #653 AP1, ADR-0049 §6: switching SSR on must not let a missing or stuck SSR
 * process hold every page request for Laravel's 10 s connect and 30 s total.
 * The page falls back to rendering in the browser (`dispatch()` answers
 * `null`, Inertia ships the empty shell), after the configured bound.
 */
beforeEach(function (): void {
    config([
        'inertia.ssr.enabled' => true,
        // No built bundle in a test run, and none is needed to talk to a socket.
        'inertia.ssr.ensure_bundle_exists' => false,
    ]);

    $this->page = ['component' => 'auth/Login', 'url' => '/login', 'props' => []];
});

it('is the gateway Inertia resolves, by either name', function (): void {
    expect(app(Gateway::class))->toBeInstanceOf(BoundedSsrGateway::class)
        ->and(app(HttpGateway::class))->toBe(app(Gateway::class));
});

it('gives up on an SSR process that accepts the connection and never answers', function (): void {
    // The kernel completes the handshake from the listen backlog, so the
    // client connects and then waits for a response that never comes.
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    expect($server)->not->toBeFalse();
    $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);

    config(['inertia.ssr.url' => "http://127.0.0.1:{$port}", 'inertia.ssr.timeout' => 0.4]);
    Log::spy();

    $failures = [];
    Event::listen(SsrRenderFailed::class, function (SsrRenderFailed $failed) use (&$failures): void {
        $failures[] = $failed->type->value;
    });

    $start = microtime(true);
    $response = app(Gateway::class)->dispatch($this->page);
    $waited = microtime(true) - $start;

    fclose($server);

    expect($response)->toBeNull()
        // Far under Laravel's 30 s; the margin is for a loaded runner.
        ->and($waited)->toBeLessThan(10.0)
        ->and($failures)->toBe(['connection']);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (mixed $message, mixed $context = []): bool => $message === 'inertia.ssr.render_failed'
            && is_array($context)
            && ($context['component'] ?? null) === 'auth/Login'
            && ($context['type'] ?? null) === 'connection')
        ->once();
});

it('answers null at once when nothing listens on the SSR port', function (): void {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);

    config(['inertia.ssr.url' => "http://127.0.0.1:{$port}"]);

    $start = microtime(true);

    expect(app(Gateway::class)->dispatch($this->page))->toBeNull()
        ->and(microtime(true) - $start)->toBeLessThan(10.0);
});

it('answers null without a request when SSR is switched off', function (): void {
    config(['inertia.ssr.enabled' => false, 'inertia.ssr.url' => 'http://127.0.0.1:1']);

    expect(app(Gateway::class)->dispatch($this->page))->toBeNull();
});

it('leaves the operator console to the browser, and only the console', function (): void {
    Http::fake(['*' => Http::response(['head' => ['<title>x</title>'], 'body' => '<div id="app"></div>'])]);
    config(['inertia.ssr.url' => 'http://ssr.test', 'inertia.ssr.console' => false]);

    $gateway = app(Gateway::class);

    expect($gateway->dispatch(['component' => 'admin/events/Dashboard', 'url' => '/admin', 'props' => []]))->toBeNull();
    Http::assertNothingSent();

    foreach (['auth/Login', 'settings/Profile', 'StaticPage', 'event/Landing', 'administration/Page'] as $component) {
        expect($gateway->dispatch(['component' => $component, 'url' => '/', 'props' => []]))->not->toBeNull($component);
    }

    Http::assertSentCount(5);
});

it('renders the console when the test suite asks for it, so its screens stay checked', function (): void {
    Http::fake(['*' => Http::response(['head' => [], 'body' => '<div id="app"></div>'])]);
    config(['inertia.ssr.url' => 'http://ssr.test', 'inertia.ssr.console' => true]);

    expect(app(Gateway::class)->dispatch(['component' => 'admin/events/Dashboard', 'url' => '/admin', 'props' => []]))->not->toBeNull();

    Http::assertSentCount(1);
});

it('leaves the console out by default, since only the test suite turns it on', function (): void {
    expect((string) file_get_contents(base_path('config/inertia.php')))
        ->toContain("env('INERTIA_SSR_CONSOLE', false)");
});

it('falls back to the shipped defaults for an unusable timeout setting', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    config(['inertia.ssr.url' => "http://127.0.0.1:{$port}", 'inertia.ssr.timeout' => 'soon', 'inertia.ssr.connect_timeout' => 0]);

    $start = microtime(true);
    $response = app(Gateway::class)->dispatch($this->page);
    fclose($server);

    // The 2 s default, not Laravel's 30.
    expect($response)->toBeNull()
        ->and(microtime(true) - $start)->toBeLessThan(10.0)
        ->and(microtime(true) - $start)->toBeGreaterThan(1.5);
});
