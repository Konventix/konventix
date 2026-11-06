<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Programme item title and description as full text (#677, D-SRC-05).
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
        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS agenda_items_search_fts_idx ON agenda_items USING gin (to_tsvector('simple', public.konventix_unaccent(left(coalesce("title", '') || ' ' || coalesce("description", ''), 100000))))
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS agenda_items_search_fts_idx');
    }
};
