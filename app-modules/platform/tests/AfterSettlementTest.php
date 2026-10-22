<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\AfterSettlement;

final class AfterSettlementProbe {}

/**
 * `AfterSettlement` (#612): an event raised inside a transaction is delivered
 * once the outermost one ends — on commit like `AfterCommit`, and on a
 * rollback too, never while the transaction is still open. Under
 * `RefreshDatabase` the test's wrapping transaction is the one that never
 * ends, so "outermost" is the level the after-commit callbacks run at.
 */
it('delivers once, after the outermost commit, not when an inner savepoint commits', function (): void {
    $seen = 0;
    Event::listen(AfterSettlementProbe::class, function () use (&$seen): void {
        $seen++;
    });
    $beforeCommit = null;

    DB::transaction(function () use (&$seen, &$beforeCommit): void {
        DB::transaction(fn () => AfterSettlement::dispatch(new AfterSettlementProbe));

        $beforeCommit = $seen;
    });

    expect($beforeCommit)->toBe(0)
        ->and($seen)->toBe(1);
});

it('delivers after the outermost rollback, as the actor that raised it', function (): void {
    $seen = [];
    Event::listen(AfterSettlementProbe::class, function () use (&$seen): void {
        $seen[] = app(ActorContext::class)->current()?->id;
    });
    $beforeRollback = null;

    try {
        DB::transaction(function () use (&$seen, &$beforeRollback): void {
            DB::transaction(function (): void {
                app(ActorContext::class)->runAs(Actor::system('platform:probe'), fn () => AfterSettlement::dispatch(new AfterSettlementProbe));
            });

            $beforeRollback = $seen;

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    expect($beforeRollback)->toBe([])
        ->and($seen)->toBe(['platform:probe']);
});

it('waits for the transaction around a rolled-back savepoint and delivers once it commits', function (): void {
    $seen = 0;
    Event::listen(AfterSettlementProbe::class, function () use (&$seen): void {
        $seen++;
    });
    $afterSavepoint = null;

    DB::transaction(function () use (&$seen, &$afterSavepoint): void {
        try {
            DB::transaction(function (): void {
                AfterSettlement::dispatch(new AfterSettlementProbe);

                throw new RuntimeException('roll the savepoint back');
            });
        } catch (RuntimeException) {
        }

        $afterSavepoint = $seen;
    });

    expect($afterSavepoint)->toBe(0)
        ->and($seen)->toBe(1);
});

it('delivers at once outside a transaction of its own', function (): void {
    $seen = 0;
    Event::listen(AfterSettlementProbe::class, function () use (&$seen): void {
        $seen++;
    });

    AfterSettlement::dispatch(new AfterSettlementProbe);

    expect($seen)->toBe(1);
});
