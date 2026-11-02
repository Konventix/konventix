<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * One operator's chain edits (a chain save, a group save or deletion) must
 * not interleave: two saves of a type would both insert position 1 and one
 * would die on the unique index, and a save naming a group must not race
 * that group's deletion. A transaction-scoped advisory lock also covers the
 * first save, when there are no rows to lock. Call it first inside the
 * transaction.
 */
trait SerialisesNoticeChainEdits
{
    private function serialiseNoticeChains(string $operatorId): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['messaging-notice-chains:'.$operatorId]);

            return;
        }

        DB::table('messaging_chain_stages')->where('operator_id', $operatorId)->lockForUpdate()->get();
    }
}
