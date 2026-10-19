<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandContext;

/**
 * Dispatches a domain event at the outermost commit, as the actor who raised
 * it and under the brand that was ambient when it was raised. A bare
 * DB::afterCommit() runs after the dispatcher's runAs() has already restored
 * the previous actor, and after a caller's own withBrand() block has put the
 * previous brand back, so an audited event would record the wrong actor and a
 * listener that reads BrandContext (Admission's seat projection, Registration's
 * quota adjustment, the metrics recorders) would see the wrong brand or none
 * (ADR-0015 step 3, R13). Either may be null; a null is not restored.
 */
final class AfterCommit
{
    public static function dispatch(object $event): void
    {
        $actor = app(ActorContext::class)->current();
        $brand = app(BrandContext::class)->current();

        DB::afterCommit(static function () use ($event, $actor, $brand): void {
            $deliver = static fn () => event($event);

            $asActor = $actor === null
                ? $deliver
                : static fn () => app(ActorContext::class)->runAs($actor, $deliver);

            if ($brand === null) {
                $asActor();

                return;
            }

            app(BrandContext::class)->withBrand($brand, $asActor);
        });
    }
}
