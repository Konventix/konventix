<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

use Illuminate\Support\Facades\DB;

/**
 * Dispatches a domain event at the outermost commit, as the actor who raised
 * it. A bare DB::afterCommit() runs after the dispatcher's runAs() has already
 * restored the previous actor, so an audited event would record the wrong one.
 */
final class AfterCommit
{
    public static function dispatch(object $event): void
    {
        $actor = app(ActorContext::class)->current();

        DB::afterCommit(fn () => $actor === null
            ? event($event)
            : app(ActorContext::class)->runAs($actor, fn () => event($event)));
    }
}
