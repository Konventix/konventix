<?php

declare(strict_types=1);

use Konventix\Platform\Storage\InternalEndpointGuard;

/**
 * S1 (access review 2026-11-07): the endpoint check the token route applies to
 * a brand's own storage. A check at save time, not protection against DNS that
 * changes later.
 */
it('refuses an endpoint on the instance\'s own network, whatever the spelling', function (string $endpoint): void {
    $guard = new InternalEndpointGuard(fn (string $host): array => []);

    expect($guard->refuses($endpoint))->toBeTrue();
})->with([
    'metadata' => 'http://169.254.169.254',
    'valkey port' => 'http://localhost:6379',
    'private' => 'http://10.0.0.5:9000',
    'private 172' => 'https://172.16.3.4',
    'private 192' => 'https://192.168.1.1/bucket',
    'ipv6 loopback' => 'http://[::1]:8080',
    'ipv6 unique local' => 'http://[fd00::1]',
    'ipv6 link local' => 'http://[fe80::1]',
    'ipv4 mapped' => 'http://[::ffff:10.0.0.5]',
    'single label' => 'http://valkey',
    'short ipv4' => 'http://127.1',
    'decimal ipv4' => 'http://2130706433',
    'hex ipv4' => 'http://0x7f.0.0.1',
    'octal ipv4' => 'http://0177.0.0.1',
    'carrier grade nat' => 'http://100.64.0.1',
    'localhost name' => 'http://app.localhost',
    'cluster name' => 'http://minio.storage.svc.cluster.local:9000',
]);

it('reads a trailing dot as the same name', function (string $endpoint): void {
    $guard = new InternalEndpointGuard(fn (string $host): array => ['203.0.113.7']);

    expect($guard->refuses($endpoint))->toBeTrue();
})->with([
    'localhost.' => 'http://localhost.',
    'localhost. with a port' => 'http://localhost.:6379',
    'a single label' => 'http://valkey.',
    'an internal suffix' => 'http://metadata.google.internal.',
]);

it('resolves a public-looking name and refuses it when it points inside', function (): void {
    $inside = new InternalEndpointGuard(fn (string $host): array => ['203.0.113.7', '10.1.2.3']);
    $outside = new InternalEndpointGuard(fn (string $host): array => ['203.0.113.7', '2001:4860:4860::8888']);

    expect($inside->refuses('https://s3.example.com'))->toBeTrue()
        ->and($outside->refuses('https://s3.example.com'))->toBeFalse()
        ->and($outside->refuses('https://8.8.8.8'))->toBeFalse();
});

it('refuses a name that does not resolve, since its owner could point it inside after saving', function (): void {
    expect((new InternalEndpointGuard(fn (string $host): array => []))->refuses('https://s3.example.test'))->toBeTrue();
});

it('lets a listed host through, and only that host', function (): void {
    config(['platform.storage.allowed_endpoint_hosts' => ['garage', 'minio.corp.example']]);
    $guard = new InternalEndpointGuard(fn (string $host): array => ['10.0.0.9']);

    expect($guard->refuses('http://garage:3900'))->toBeFalse()
        ->and($guard->refuses('http://MINIO.corp.example'))->toBeFalse()
        ->and($guard->refuses('http://valkey'))->toBeTrue();
});
