<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandContext;

/**
 * Dispatches an event once the outermost transaction has ended — committed
 * **or rolled back** — as the actor and under the brand that were ambient
 * when it was raised (the `AfterCommit` shape).
 *
 * For what an attempt records whatever its caller does next — Resources' row
 * hold (ADR-0090, row tickets design §6.3, §12): the submission that finds no
 * row rolls back, and so does every submission a deadlock aborted. `AfterCommit` would drop those events with
 * the rollback; dispatching at once would run the metrics listener's own
 * query inside a transaction PostgreSQL has already aborted — "no statement
 * may follow" a deadlock, which is the failure `AssignPlacesToRegistration`
 * documents. So the delivery waits until no transaction is open any more.
 *
 * A rolled-back savepoint (the five-row retry loop's, a nested Action's)
 * re-arms the delivery on the transaction around it; the level counted as
 * outermost is the one whose commit runs the after-commit callbacks — zero
 * in production, the test's wrapping transaction under `RefreshDatabase`.
 * Delivered at most once. Outside any transaction it delivers at once.
 */
final class AfterSettlement
{
    public static function dispatch(object $event): void
    {
        $actor = app(ActorContext::class)->current();
        $brand = app(BrandContext::class)->current();
        $delivered = false;

        $deliver = static function () use ($event, $actor, $brand, &$delivered): void {
            if ($delivered) {
                return;
            }

            $delivered = true;

            $asActor = $actor === null
                ? static fn () => event($event)
                : static fn () => app(ActorContext::class)->runAs($actor, static fn () => event($event));

            if ($brand === null) {
                $asActor();

                return;
            }

            app(BrandContext::class)->withBrand($brand, $asActor);
        };

        self::arm($deliver);
    }

    private static function arm(callable $deliver): void
    {
        DB::afterCommit($deliver);

        if (DB::transactionLevel() === 0) {
            return;
        }

        DB::afterRollBack(static function () use ($deliver): void {
            if (self::settled()) {
                $deliver();

                return;
            }

            // Only a savepoint rolled back: wait for the transaction around it.
            self::arm($deliver);
        });
    }

    /** Whether the transaction that just rolled back was the outermost one. */
    private static function settled(): bool
    {
        $level = DB::transactionLevel();

        if ($level === 0) {
            return true;
        }

        /** The connection's own manager — `RefreshDatabase` swaps in the testing one. */
        $manager = app('db.transactions');

        return $manager->afterCommitCallbacksShouldBeExecuted($level);
    }
}
