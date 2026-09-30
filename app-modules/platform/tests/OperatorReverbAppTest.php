<?php

declare(strict_types=1);

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Realtime\OperatorReverbApp;

/**
 * The operator console's own Reverb application (#374, D-RVB-01): derived
 * from APP_KEY so no chart, secret store or database row has to carry it,
 * and pinned by hand only through the three REVERB_OPERATOR_* overrides.
 */
it('derives the credentials with HMAC-SHA256 of APP_KEY over the fixed labels', function (): void {
    $appKey = 'base64:c29tZS1maXhlZC1rZXk=';

    $app = OperatorReverbApp::derive($appKey);

    // By construction: id = "op" + the first 24 hex characters of the MAC
    // over "konventix.reverb.operator.id"; key and secret = the first 40 hex
    // characters of the MACs over ".key" and ".secret".
    expect($app?->id)->toBe('op'.substr(hash_hmac('sha256', 'konventix.reverb.operator.id', $appKey), 0, 24))
        ->and($app?->key)->toBe(substr(hash_hmac('sha256', 'konventix.reverb.operator.key', $appKey), 0, 40))
        ->and($app?->secret)->toBe(substr(hash_hmac('sha256', 'konventix.reverb.operator.secret', $appKey), 0, 40));
});

it('is stable for one APP_KEY and changes with it', function (): void {
    $first = OperatorReverbApp::derive('base64:b25lLWtleQ==');
    $again = OperatorReverbApp::derive('base64:b25lLWtleQ==');
    $rotated = OperatorReverbApp::derive('base64:YW5vdGhlci1rZXk=');

    expect($again)->toEqual($first)
        ->and($rotated?->id)->not->toBe($first?->id)
        ->and($rotated?->key)->not->toBe($first?->key)
        ->and($rotated?->secret)->not->toBe($first?->secret);
});

it('has the shapes Reverb and the brand apps use, and never a brand app\'s credentials', function (): void {
    $app = OperatorReverbApp::derive('base64:c2hhcGUta2V5');
    $brand = Brand::factory()->create();

    // 2 + 24 = 26 characters like a brand's ULID id; 40 like Brand's Str::random(40).
    expect($app?->id)->toMatch('/^op[0-9a-f]{24}$/')
        ->and($app?->key)->toMatch('/^[0-9a-f]{40}$/')
        ->and($app?->secret)->toMatch('/^[0-9a-f]{40}$/')
        ->and($app?->id)->not->toBe($brand->getKey())
        ->and($app?->key)->not->toBe($brand->reverb_app_key)
        ->and($app?->key)->not->toBe($app?->secret);
});

it('lets each override win on its own', function (): void {
    config([
        'app.key' => 'base64:b3ZlcnJpZGUta2V5',
        'reverb.operator' => ['app_id' => null, 'key' => 'pinned-key', 'secret' => null],
    ]);

    $app = OperatorReverbApp::fromConfig(config());
    $derived = OperatorReverbApp::derive('base64:b3ZlcnJpZGUta2V5');

    expect($app?->key)->toBe('pinned-key')
        ->and($app?->id)->toBe($derived?->id)
        ->and($app?->secret)->toBe($derived?->secret);
});

it('has no operator app without an APP_KEY, unless all three overrides are set', function (): void {
    expect(OperatorReverbApp::derive(''))->toBeNull()
        ->and(OperatorReverbApp::derive('', 'op-id', 'op-key', null))->toBeNull()
        ->and(OperatorReverbApp::derive('', 'op-id', 'op-key', 'op-secret'))
        ->toEqual(new OperatorReverbApp('op-id', 'op-key', 'op-secret'));

    config(['app.key' => '', 'reverb.operator' => ['app_id' => null, 'key' => null, 'secret' => null]]);

    expect(OperatorReverbApp::fromConfig(config()))->toBeNull();
});

it('registers the operator app as its own broadcast connection at boot', function (): void {
    $app = OperatorReverbApp::fromConfig(config());

    expect($app)->not->toBeNull()
        ->and(config('broadcasting.connections.'.OperatorReverbApp::CONNECTION))->toMatchArray([
            'driver' => 'reverb',
            'key' => $app?->key,
            'secret' => $app?->secret,
            'app_id' => $app?->id,
        ])
        // Host, port, scheme and path are the reverb connection's own.
        ->and(config('broadcasting.connections.'.OperatorReverbApp::CONNECTION.'.options'))
        ->toBe(config('broadcasting.connections.reverb.options'))
        // The brand-swapped connection keeps its own credentials.
        ->and(config('broadcasting.connections.reverb.key'))->not->toBe($app?->key);
});

it('names the operator connection only while Reverb is the broadcaster', function (): void {
    config(['broadcasting.default' => 'null']);
    expect(OperatorReverbApp::broadcastConnection(config()))->toBeNull();

    config(['broadcasting.default' => 'reverb']);
    expect(OperatorReverbApp::broadcastConnection(config()))->toBe(OperatorReverbApp::CONNECTION);
});
