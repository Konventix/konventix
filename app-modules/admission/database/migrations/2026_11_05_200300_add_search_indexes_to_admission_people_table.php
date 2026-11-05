<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The attendee read model, searched across all events by the console (#677, D-SRC-05). `AttendeeListQuery` was per event and needed none; the cross-event `AttendeeSearchQuery` reads every holder and buyer of the brands.
     *
     * Expression indexes on `public.konventix_unaccent()` (created by the
     * Platform migration `2026_11_05_200000`, which sorts first): no stored
     * column, no table rewrite, no model or export change. The expression must
     * read exactly like the one the search builds (`LikeTerm::fold`,
     * `FullText::vector`). `CREATE INDEX` takes a SHARE lock: reads go on,
     * writes to this table wait until the build ends (seconds at the sizes we
     * expect; see docs/operations.md).
     */
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS admission_people_display_name_trgm_idx ON admission_people USING gin (public.konventix_unaccent("display_name") gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS admission_people_email_trgm_idx ON admission_people USING gin (public.konventix_unaccent("email") gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS admission_people_username_trgm_idx ON admission_people USING gin (public.konventix_unaccent("username") gin_trgm_ops)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS admission_people_display_name_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS admission_people_email_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS admission_people_username_trgm_idx');
    }
};
