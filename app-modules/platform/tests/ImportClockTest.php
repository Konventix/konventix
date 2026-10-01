<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Konventix\Platform\Imports\ImportClock;
use Konventix\Platform\Imports\ImportContext;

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
