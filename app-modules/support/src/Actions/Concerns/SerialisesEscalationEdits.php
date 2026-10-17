<?php

declare(strict_types=1);

namespace Konventix\Support\Actions\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * One operator's escalation edits (the stage list, group deletion) must not
 * interleave: two stage saves would both insert position 1 and one would die
 * on the unique index, and a stage save naming a group must not race that
 * group's deletion (#495). A transaction-scoped advisory lock also covers
 * the first save, when there are no rows to lock. Call it first inside the
 * transaction.
 */
trait SerialisesEscalationEdits
{
    private function serialiseEscalation(string $operatorId): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['support-escalation:'.$operatorId]);

            return;
        }

        DB::table('support_escalation_stages')->where('operator_id', $operatorId)->lockForUpdate()->get();
    }
}
