<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One live `first` label job per admission (#655, D-BDG-01), enforced by the
 * database: two workers on one check-in, or on two check-ins of one
 * admission, cannot both queue the visitor's label.
 *
 * "Live" is every status but `expired` and `failed`: a job that never put a
 * label on the visitor does not stop the next check-in after a cancel from
 * printing. Rows written before the index may hold duplicates; the oldest of
 * each admission (by `created_at`, then `id`) is kept and the others go,
 * before the index is built. A `reprint` ledger line (`BadgeIssuance`) does
 * not reference a job, so deleting a duplicate loses no history.
 */
return new class extends Migration
{
    private const string INDEX = 'admission_label_jobs_one_live_first';

    public function up(): void
    {
        DB::statement(<<<'SQL'
            DELETE FROM admission_label_jobs
            WHERE id IN (
                SELECT id FROM (
                    SELECT id, row_number() OVER (PARTITION BY admission_id ORDER BY created_at, id) AS position
                    FROM admission_label_jobs
                    WHERE kind = 'first' AND status NOT IN ('expired', 'failed')
                ) AS ranked
                WHERE position > 1
            )
        SQL);

        DB::statement('CREATE UNIQUE INDEX '.self::INDEX." ON admission_label_jobs (admission_id) WHERE kind = 'first' AND status NOT IN ('expired', 'failed')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::INDEX);
    }
};
