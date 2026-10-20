<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Messaging\Bounces\VerpToken;

/**
 * D4: the token that rides the envelope sender and our own Message-ID. Pure
 * HMAC over the delivery-log id with a key derived from APP_KEY; verified
 * case-insensitively and against every previous key. `verpToken*` helpers
 * are scoped to this file (.ai/rules/tests.md).
 */
function verpTokenId(): string
{
    return (string) Str::ulid();
}

it('round-trips a message id and is 37 characters of lower case', function (): void {
    $id = verpTokenId();
    $token = app(VerpToken::class)->forMessage($id);

    expect($token)->toHaveLength(VerpToken::LENGTH)
        ->and($token)->toBe(strtolower($token))
        ->and($token)->toStartWith(strtolower($id).'-')
        ->and(app(VerpToken::class)->verify($token))->toBe($id);
});

it('accepts the token in any case, as MTAs and IMAP servers may change it', function (): void {
    $id = verpTokenId();
    $token = app(VerpToken::class)->forMessage($id);

    expect(app(VerpToken::class)->verify(strtoupper($token)))->toBe($id)
        ->and(app(VerpToken::class)->verify('  '.$token.' '))->toBe($id);
});

it('refuses a tampered, truncated or foreign token', function (string $mutation): void {
    $id = verpTokenId();
    $token = app(VerpToken::class)->forMessage($id);

    $candidate = match ($mutation) {
        'signature' => substr($token, 0, -1).($token[-1] === 'a' ? 'b' : 'a'),
        'id' => strtolower(verpTokenId()).substr($token, 26),
        'truncated' => substr($token, 0, 30),
        'garbage' => 'not-a-token',
    };

    expect(app(VerpToken::class)->verify($candidate))->toBeNull();
})->with(['signature', 'id', 'truncated', 'garbage']);

it('verifies a token signed with a previous APP_KEY, and not one with an unknown key', function (): void {
    $id = verpTokenId();
    $old = 'base64:'.base64_encode(random_bytes(32));
    $current = config('app.key');

    config(['app.key' => $old]);
    $token = app(VerpToken::class)->forMessage($id);

    config(['app.key' => $current, 'app.previous_keys' => [$old]]);
    expect(app(VerpToken::class)->verify($token))->toBe($id);

    config(['app.previous_keys' => []]);
    expect(app(VerpToken::class)->verify($token))->toBeNull();
});

it('refuses to sign without an APP_KEY', function (): void {
    config(['app.key' => '']);

    expect(fn () => app(VerpToken::class)->forMessage(verpTokenId()))->toThrow(RuntimeException::class);
});

it('skips a blank or malformed previous key instead of failing the verification', function (): void {
    $id = verpTokenId();
    $token = app(VerpToken::class)->forMessage($id);

    config(['app.previous_keys' => ['', '   ', 'base64:', 'base64:not*valid*base64']]);

    expect(app(VerpToken::class)->verify($token))->toBe($id)
        ->and(app(VerpToken::class)->verify(strtolower(verpTokenId()).substr($token, 26)))->toBeNull();
});

it('refuses a VERP base without an @', function (): void {
    expect(fn () => app(VerpToken::class)->verpAddress('bounces', verpTokenId()))->toThrow(InvalidArgumentException::class);
});

it('reads MAIL_BOUNCE_VERP as a yes/no word', function (string $value, bool $verp): void {
    $_SERVER['MAIL_BOUNCE_VERP'] = $_ENV['MAIL_BOUNCE_VERP'] = $value;

    try {
        $config = require config_path('messaging.php');
    } finally {
        unset($_SERVER['MAIL_BOUNCE_VERP'], $_ENV['MAIL_BOUNCE_VERP']);
    }

    expect($config['bounces']['verp'])->toBe($verp);
})->with([['off', false], ['no', false], ['false', false], ['0', false], ['on', true], ['yes', true], ['true', true], ['1', true]]);

it('builds the VERP address and the Message-ID value from the token', function (): void {
    $id = verpTokenId();
    $token = app(VerpToken::class)->forMessage($id);

    expect(app(VerpToken::class)->verpAddress('bounces@mail.example.org', $id))->toBe("bounces+{$token}@mail.example.org")
        ->and(app(VerpToken::class)->messageIdHeader($id, 'Crew@SXLan.example'))->toBe("{$token}@SXLan.example");
});

it('keeps the feature off when nothing is configured', function (): void {
    expect(config('messaging.bounces.address'))->toBeNull()
        ->and(config('messaging.bounces.verp'))->toBeTrue()
        ->and(config('messaging.bounces.imap.port'))->toBe(993)
        ->and(config('messaging.bounces.imap.encryption'))->toBe('ssl')
        ->and(config('messaging.bounces.imap.folder'))->toBe('INBOX')
        ->and(config('messaging.bounces.per_run'))->toBe(200)
        ->and(config('messaging.bounces.max_bytes'))->toBe(2 * 1024 * 1024)
        ->and(config('messaging.bounces.soft_threshold'))->toBe(3)
        ->and(config('messaging.bounces.soft_window_days'))->toBe(7);
});
