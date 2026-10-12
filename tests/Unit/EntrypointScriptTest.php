<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Which cache is built where (ADR-0049 §2, amended 2026-10-12)
|--------------------------------------------------------------------------
|
| The event map and a compiled-view seed are built at image build; config and
| routes freeze the deployment (the environment, Livewire's APP_KEY-hashed
| route, the Horizon/Pulse paths) and are built by the entrypoint at every
| start. KONVENTIX_RUNTIME_CACHES=true is the one-release rollback to all four
| at start. Only the built image can show the result — the CI smoke step runs
| the entrypoint — so these pin the text the result follows from.
|
*/

$entrypoint = fn (): string => (string) file_get_contents(dirname(__DIR__, 2).'/docker/entrypoint.sh');
$dockerfile = fn (): string => (string) file_get_contents(dirname(__DIR__, 2).'/Dockerfile');

/**
 * The script with comments and the rollback branches cut out: what runs on
 * every start, whatever the flag says.
 */
$unconditional = function () use ($entrypoint): string {
    $code = (string) preg_replace('/^\s*#.*\n/m', '', $entrypoint());

    return (string) preg_replace('/^if \[ "\$\{KONVENTIX_RUNTIME_CACHES[^\n]*\n(?:.*\n)*?^fi\n/m', '', $code);
};

/**
 * @return list<string> the bodies of the `if … KONVENTIX_RUNTIME_CACHES … = "true"` branches
 */
$rollbackBranches = function () use ($entrypoint): array {
    $code = (string) preg_replace('/^\s*#.*\n/m', '', $entrypoint());
    preg_match_all('/^if \[ "\$\{KONVENTIX_RUNTIME_CACHES:-false\}" = "true" \]; then\n((?:(?!^(?:else|fi)\b).*\n)*)/m', $code, $matches);

    return $matches[1];
};

it('builds the config and route caches on every start', function () use ($unconditional): void {
    $code = $unconditional();

    expect($code)->toMatch('/^php artisan config:cache$/m')
        ->and($code)->toMatch('/^php artisan route:cache$/m')
        // config first: route:cache boots the application on its cache.
        ->and(strpos($code, 'config:cache'))->toBeLessThan((int) strpos($code, 'route:cache'));
});

it('builds the view and event caches at start only on the rollback flag', function () use ($unconditional, $rollbackBranches): void {
    expect($unconditional())->not->toContain('view:cache')
        ->and($unconditional())->not->toContain('event:cache');

    $branches = implode("\n", $rollbackBranches());

    expect($branches)->toContain('php artisan view:cache')
        ->and($branches)->toContain('php artisan event:cache')
        // The image's read-only event map must not win over the one the
        // rollback writes into bootstrap/cache, in the role either.
        ->and($branches)->toMatch('/^\s*unset APP_EVENTS_CACHE$/m');
});

it('seeds the compiled views from the image with their timestamps', function () use ($entrypoint): void {
    expect($entrypoint())->toContain('cp -pR /opt/konventix-cache/views/. "$compiled"/')
        ->and($entrypoint())->toContain('compiled="${VIEW_COMPILED_PATH:-storage/framework/views}"')
        // Still the package manifests first, or artisan cannot boot on an
        // empty bootstrap/cache mount.
        ->and($entrypoint())->toContain('cp /opt/bootstrap-cache/*.php bootstrap/cache/');
});

it('hands over to the role command as PID 1', function () use ($entrypoint): void {
    $lines = array_values(array_filter(
        preg_split('/\R/', trim($entrypoint())) ?: [],
        fn (string $line): bool => trim($line) !== '' && ! str_starts_with(trim($line), '#'),
    ));

    expect($lines[0])->toBe('set -e')
        ->and(end($lines))->toBe('exec "$@"');
});

it('bakes the event map and the view seed at build, and neither config nor routes', function () use ($dockerfile): void {
    $contents = $dockerfile();
    $code = (string) preg_replace('/^\s*#.*\n/m', '', $contents);

    expect($code)->toContain('APP_EVENTS_CACHE=/opt/konventix-cache/events.php php artisan event:cache')
        ->and($code)->toContain('VIEW_COMPILED_PATH=/opt/konventix-cache/views php artisan view:cache')
        ->and($code)->not->toMatch('/php artisan (?:config|route):cache/')
        // The runtime reads the baked map; the compiled path stays writable.
        ->and($code)->toMatch('/^ENV APP_EVENTS_CACHE=\/opt\/konventix-cache\/events\.php$/m')
        ->and($code)->not->toMatch('/^ENV[^\n]*VIEW_COMPILED_PATH/m')
        ->and($code)->not->toMatch('/^ENV[^\n]*APP_ROUTES_CACHE/m')
        ->and($code)->toContain('COPY --from=build --chown=root:root /opt/konventix-cache /opt/konventix-cache');
});
