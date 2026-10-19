<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Brands\BrandContext;

final class AfterCommitProbe {}

it('delivers a deferred event as the actor that raised it, after the outer commit', function (): void {
    $seen = [];
    Event::listen(AfterCommitProbe::class, function () use (&$seen): void {
        $seen[] = app(ActorContext::class)->current()?->id;
    });

    $context = app(ActorContext::class);
    $ranBeforeCommit = null;

    DB::transaction(function () use ($context, &$seen, &$ranBeforeCommit): void {
        DB::transaction(function () use ($context): void {
            $context->runAs(Actor::system('x'), fn () => AfterCommit::dispatch(new AfterCommitProbe));
        });

        // The runAs has ended and the outer transaction is still open.
        $ranBeforeCommit = $seen !== [];
    });

    expect($ranBeforeCommit)->toBeFalse()
        ->and($seen)->toBe(['x'])
        ->and($context->current())->toBeNull();
});

it('dispatches without an actor when none is ambient', function (): void {
    $seen = ['unset'];
    Event::listen(AfterCommitProbe::class, function () use (&$seen): void {
        $seen = [app(ActorContext::class)->current()];
    });

    DB::transaction(fn () => AfterCommit::dispatch(new AfterCommitProbe));

    expect($seen)->toBe([null]);
});

it('restores the brand that was ambient when the event was raised, even after the caller\'s own block ended', function (): void {
    $brand = $this->withBrand();
    $seen = ['unset'];
    Event::listen(AfterCommitProbe::class, function () use (&$seen): void {
        $seen = [app(BrandContext::class)->id()];
    });

    DB::transaction(function (): void {
        AfterCommit::dispatch(new AfterCommitProbe);

        // The caller's withBrand() block is over by the time the outer
        // transaction commits.
        app(BrandContext::class)->forget();
    });

    expect($seen)->toBe([$brand->id])
        ->and(app(BrandContext::class)->current())->toBeNull();
});

it('restores brand and actor together, and leaves both as they were afterwards', function (): void {
    $brand = $this->withBrand();
    $seen = [];
    Event::listen(AfterCommitProbe::class, function () use (&$seen): void {
        $seen[] = [app(ActorContext::class)->current()?->id, app(BrandContext::class)->id()];
    });

    DB::transaction(function (): void {
        app(ActorContext::class)->runAs(Actor::system('x'), fn () => AfterCommit::dispatch(new AfterCommitProbe));
        app(BrandContext::class)->forget();
    });

    expect($seen)->toBe([['x', $brand->id]])
        ->and(app(ActorContext::class)->current())->toBeNull()
        ->and(app(BrandContext::class)->current())->toBeNull();
});
