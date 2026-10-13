<?php

declare(strict_types=1);

use Konventix\Platform\Caching\RequestMemo;

it('runs the callback once per key, nulls included', function (): void {
    $memo = app(RequestMemo::class);
    $calls = 0;
    $read = function (string $key) use ($memo, &$calls): mixed {
        return $memo->remember($key, function () use (&$calls): ?string {
            $calls++;

            return null;
        });
    };

    expect($read('a'))->toBeNull()
        ->and($read('a'))->toBeNull()
        ->and($calls)->toBe(1)
        ->and($memo->has('a'))->toBeTrue();

    $read('b');
    expect($calls)->toBe(2);
});

it('does not keep the result of a callback that threw', function (): void {
    $memo = app(RequestMemo::class);

    expect(fn () => $memo->remember('a', fn () => throw new LogicException('boom')))->toThrow(LogicException::class)
        ->and($memo->has('a'))->toBeFalse()
        ->and($memo->remember('a', fn (): string => 'ok'))->toBe('ok');
});

it('forgets a key and a prefix', function (): void {
    $memo = app(RequestMemo::class);
    $memo->remember('x.1', fn (): int => 1);
    $memo->remember('x.2', fn (): int => 2);
    $memo->remember('y.1', fn (): int => 3);

    $memo->forget('x.1');
    expect($memo->has('x.1'))->toBeFalse()->and($memo->has('x.2'))->toBeTrue();

    $memo->forgetPrefix('x.');
    expect($memo->has('x.2'))->toBeFalse()->and($memo->has('y.1'))->toBeTrue();
});

it('starts empty on the next request', function (): void {
    app(RequestMemo::class)->remember('a', fn (): int => 1);

    app()->forgetScopedInstances();

    expect(app(RequestMemo::class)->has('a'))->toBeFalse();
});
