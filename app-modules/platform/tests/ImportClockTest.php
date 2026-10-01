<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Imports\ImportClock;
use Konventix\Platform\Imports\ImportContext;
use Laravel\Octane\Events\RequestTerminated;

it('freezes now() for the callback and releases it afterwards', function (): void {
    $inside = ImportClock::at(Carbon::parse('2022-11-11 17:00:00', 'UTC'), fn () => now()->toDateTimeString());

    expect($inside)->toBe('2022-11-11 17:00:00')
        ->and(now()->year)->toBeGreaterThan(2025);
});

it('releases the clock when the callback throws', function (): void {
    try {
        ImportClock::at(Carbon::parse('2022-01-01', 'UTC'), fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    expect(Carbon::hasTestNow())->toBeFalse();
});

it('restores an outer frozen time instead of clearing it', function (): void {
    $this->travelTo('2026-10-01 12:00:00');

    ImportClock::at(Carbon::parse('2022-01-01', 'UTC'), fn () => null);

    expect(now()->toDateTimeString())->toBe('2026-10-01 12:00:00');
});

it('is inactive unless a request or run() activates it', function (): void {
    $context = app(ImportContext::class);

    expect($context->active())->toBeFalse()
        ->and($context->run(fn () => app(ImportContext::class)->active()))->toBeTrue()
        ->and($context->active())->toBeFalse();
});

it('keeps the context active through nested runs', function (): void {
    $context = app(ImportContext::class);

    $context->run(function () use ($context): void {
        $context->run(fn () => null);

        expect($context->active())->toBeTrue();
    });

    expect($context->active())->toBeFalse();
});

it('covers after-commit callbacks when it wraps the transaction', function (): void {
    $seen = [];

    ImportClock::at(Carbon::parse('2022-11-11 17:00:00', 'UTC'), function () use (&$seen): void {
        app(ImportContext::class)->run(function () use (&$seen): void {
            DB::transaction(function () use (&$seen): void {
                DB::afterCommit(function () use (&$seen): void {
                    $seen = [app(ImportContext::class)->active(), now()->toDateTimeString()];
                });
            });
        });
    });

    expect($seen)->toBe([true, '2022-11-11 17:00:00']);
});

it('restores the outer frozen time after a nested call, and null after the outer one', function (): void {
    $outer = Carbon::parse('2022-01-01 10:00:00', 'UTC');
    $inner = Carbon::parse('2021-06-06 06:00:00', 'UTC');
    $afterInner = null;

    ImportClock::at($outer, function () use ($inner, &$afterInner): void {
        ImportClock::at($inner, fn () => null);
        $afterInner = now()->toDateTimeString();
    });

    expect($afterInner)->toBe('2022-01-01 10:00:00')
        ->and(Carbon::hasTestNow())->toBeFalse();
});

it('clears a leaked frozen clock when Octane terminates the request', function (): void {
    Carbon::setTestNow('2022-01-01');

    event(new RequestTerminated(app(), app(), new Request, new Response));

    expect(Carbon::hasTestNow())->toBeFalse();
})->skip(! class_exists(RequestTerminated::class), 'Octane is not installed');
