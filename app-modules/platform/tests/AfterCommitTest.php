<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\AfterCommit;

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
