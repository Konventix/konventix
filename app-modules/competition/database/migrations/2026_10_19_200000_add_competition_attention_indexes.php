<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The console dashboard's competition lines (ADR-0015 step 4, addendum
     * §7) ask, per selected brand, for the matches with an open dispute and
     * the score entries nobody has verified or rejected yet. Both are a few
     * rows among many, so partial indexes hold exactly them. Small tables
     * today: a plain `CREATE INDEX` inside the migration's transaction, with
     * the module's 5-second lock timeout so a busy table fails the migrate
     * Job instead of stalling the site.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('CREATE INDEX competition_matches_open_disputes_index ON competition_matches (brand_id, competition_id) WHERE disputed_at IS NOT NULL AND dispute_resolved_at IS NULL');
        DB::statement('CREATE INDEX competition_score_entries_unverified_index ON competition_score_entries (brand_id, stage_id) WHERE verified_at IS NULL AND rejected_at IS NULL');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS competition_matches_open_disputes_index');
        DB::statement('DROP INDEX IF EXISTS competition_score_entries_unverified_index');
    }
};
