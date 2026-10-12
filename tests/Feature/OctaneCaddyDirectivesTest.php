<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| Caddy directives through Octane's own stub (0.24.0 spec §4c, #257)
|--------------------------------------------------------------------------
|
| `config/octane.php` `caddy.env.CADDY_SERVER_EXTRA_DIRECTIVES` is spread last
| over the environment `octane:start --server=frankenphp` gives Caddy, and the
| stub interpolates it inside its `route` block ahead of `php_server`. Two
| directives ride on it: PHP under /storage/ answers 404, and Vite's hashed
| output under /build/assets/ is cached immutably — but not the unhashed
| /build/manifest.json.
|
*/

$directives = fn (): string => (string) config('octane.caddy.env.CADDY_SERVER_EXTRA_DIRECTIVES');

/**
 * Caddy's path matchers in Go regexp syntax; the two patterns used here mean
 * the same in PCRE.
 */
$storagePhpPattern = function () use ($directives): string {
    preg_match('/^@konventixStoragePhp path_regexp (\S+)$/m', $directives(), $match);

    return '#'.($match[1] ?? 'no-pattern-found').'#';
};

it('caches only the hashed build assets as immutable', function () use ($directives): void {
    $value = $directives();

    expect($value)->toMatch('/^@konventixBuildAssets \{\n\s+path \/build\/assets\/\*\n\s+file\n\}$/m')
        ->and($value)->toMatch('/^header @konventixBuildAssets Cache-Control "public, max-age=31536000, immutable"$/m')
        // Not the whole /build tree: manifest.json keeps its name.
        ->and($value)->not->toContain('path /build/*')
        ->and($value)->not->toContain('manifest.json');

    expect(fnmatch('/build/assets/*', '/build/assets/app-Bx1c9.js'))->toBeTrue()
        ->and(fnmatch('/build/assets/*', '/build/manifest.json'))->toBeFalse();
});

it('refuses php under the storage link', function () use ($directives, $storagePhpPattern): void {
    expect($directives())->toMatch('/^respond @konventixStoragePhp 404$/m');

    $pattern = $storagePhpPattern();

    foreach (['/storage/evil.php', '/storage/media/x/Evil.PHP', '//storage/evil.php', '/storage/evil.php/path-info'] as $path) {
        expect(preg_match($pattern, $path))->toBe(1, $path);
    }

    foreach (['/storage/media/photo.jpg', '/build/assets/app.js', '/shop', '/frankenphp-worker.php'] as $path) {
        expect(preg_match($pattern, $path))->toBe(0, $path);
    }
});

/**
 * The binary is in the CI image (the toolchain stage is the FrankenPHP base)
 * and in the Sail project root after the first `octane:start`; the check is
 * skipped where neither exists.
 */
it('adapts in octane\'s stub with the directives ahead of php_server', function () use ($directives): void {
    $binary = collect(['/usr/local/bin/frankenphp', base_path('frankenphp')])->first(fn (string $path): bool => is_executable($path));

    if ($binary === null) {
        $this->markTestSkipped('No FrankenPHP binary to adapt the Caddyfile with.');
    }

    $process = new Process(
        [$binary, 'adapt', '--config', base_path('vendor/laravel/octane/src/Commands/stubs/Caddyfile'), '--adapter', 'caddyfile'],
        base_path(),
        [
            'APP_PUBLIC_PATH' => public_path(),
            'CADDY_GLOBAL_OPTIONS' => 'auto_https disable_redirects',
            'CADDY_SERVER_ADMIN_HOST' => 'localhost',
            'CADDY_SERVER_ADMIN_PORT' => '2019',
            'CADDY_SERVER_LOG_LEVEL' => 'WARN',
            'CADDY_SERVER_LOGGER' => 'json',
            'CADDY_SERVER_SERVER_NAME' => 'http://:8000',
            'CADDY_SERVER_WORKER_DIRECTIVE' => 'num 1',
            'CADDY_SERVER_WATCH_DIRECTIVES' => '',
            'CADDY_EXTRA_CONFIG' => '',
            'XDG_CONFIG_HOME' => sys_get_temp_dir(),
            'XDG_DATA_HOME' => sys_get_temp_dir(),
            ...config('octane.caddy.env'),
        ],
    );
    $process->mustRun();

    $config = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $routes = $config['apps']['http']['servers']['srv0']['routes'][0]['handle'][0]['routes'];
    $handlers = array_map(fn (array $route): string => $route['handle'][0]['handler'], $routes);

    // root + encode, then ours, then php_server's rewrite and handlers.
    expect(array_slice($handlers, 1, 3))->toBe(['static_response', 'headers', 'rewrite'])
        ->and($routes[1]['match'][0]['path_regexp']['pattern'])->toBe('(?i)/storage/.*\.php')
        ->and($routes[1]['handle'][0]['status_code'])->toBe(404)
        ->and($routes[2]['match'][0])->toBe(['file' => [], 'path' => ['/build/assets/*']])
        ->and($routes[2]['handle'][0]['response']['set']['Cache-Control'])->toBe(['public, max-age=31536000, immutable'])
        ->and($directives())->not->toBe('');
});
