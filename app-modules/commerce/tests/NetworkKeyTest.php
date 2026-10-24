<?php

declare(strict_types=1);

use Konventix\Commerce\WaitingRoom\NetworkKey;

/**
 * The waiting room's network ceiling counts an IPv4 address or an IPv6 /64,
 * under an HMAC on `app.key` (#367). The end-to-end behaviour (one counter
 * for a /64, the stored counter key) is in `WaitingRoomTest`.
 */
it('counts an IPv4 address as itself and an IPv6 address as its /64', function (string $ip, string $bucket): void {
    expect(NetworkKey::bucket($ip))->toBe($bucket);
})->with([
    'IPv4' => ['203.0.113.7', '203.0.113.7'],
    'IPv4 neighbour is not its neighbour\'s bucket' => ['203.0.113.8', '203.0.113.8'],
    'IPv6' => ['2001:db8:1:2::1', '20010db800010002/64'],
    'IPv6, other host bits' => ['2001:db8:1:2:aaaa:bbbb:cccc:dddd', '20010db800010002/64'],
    'IPv6, long upper-case form' => ['2001:0DB8:0001:0002:FFFF:FFFF:FFFF:FFFF', '20010db800010002/64'],
    'IPv6, next /64' => ['2001:db8:1:3::1', '20010db800010003/64'],
    'IPv6 loopback' => ['::1', '0000000000000000/64'],
    'IPv6 with a zone' => ['fe80::1%eth0', 'fe80000000000000/64'],
    'IPv4-mapped IPv6 is the IPv4 address' => ['::ffff:203.0.113.7', '203.0.113.7'],
    'IPv4-mapped IPv6, hex form' => ['::ffff:cb00:7107', '203.0.113.7'],
    'surrounding blanks' => ['  203.0.113.7 ', '203.0.113.7'],
    'not an address' => ['Not-An-IP', 'raw:not-an-ip'],
    'empty' => ['', 'raw:'],
]);

it('counts a missing address as the empty one', function (): void {
    expect(NetworkKey::bucket(null))->toBe('raw:');
});

it('keys the bucket with an HMAC on the app key, in its own domain and per brand', function (): void {
    $key = NetworkKey::of('brand-1', '203.0.113.7');

    expect($key)->toMatch('/^[0-9a-f]{64}$/')
        ->and($key)->toBe(hash_hmac('sha256', 'network:brand-1:203.0.113.7', (string) config('app.key')))
        // What the key was before #367, and the other things an attacker
        // who knows the address space would try without the secret.
        ->and($key)->not->toBe(hash('sha256', '203.0.113.7'))
        ->and($key)->not->toBe(hash('sha256', 'network:brand-1:203.0.113.7'))
        ->and($key)->not->toBe(hash_hmac('sha256', 'network:brand-1:203.0.113.7', ''))
        // The same network is unrelated keys on two brands.
        ->and($key)->not->toBe(NetworkKey::of('brand-2', '203.0.113.7'));
});

it('derives a different key under another app key, so a key cannot be recomputed without the secret', function (): void {
    $before = NetworkKey::of('brand-1', '203.0.113.7');

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

    expect(NetworkKey::of('brand-1', '203.0.113.7'))->not->toBe($before);
});

it('gives every address of one IPv6 /64 the same key and another /64 a different one', function (): void {
    $key = NetworkKey::of('brand-1', '2001:db8:1:2::1');

    expect(NetworkKey::of('brand-1', '2001:db8:1:2:aaaa:bbbb:cccc:dddd'))->toBe($key)
        ->and(NetworkKey::of('brand-1', '2001:db8:1:3::1'))->not->toBe($key)
        ->and(NetworkKey::of('brand-1', '::ffff:203.0.113.7'))->toBe(NetworkKey::of('brand-1', '203.0.113.7'))
        ->and(NetworkKey::of('brand-1', '203.0.113.8'))->not->toBe(NetworkKey::of('brand-1', '203.0.113.7'));
});
