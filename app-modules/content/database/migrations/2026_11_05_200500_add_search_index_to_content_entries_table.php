<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Entry title, teaser and body as full text (#677, D-SRC-05).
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
        // The title and slug "contains" sits in the same OR as the full text, so
        // all branches must be indexed or the planner scans the table and builds
        // every row's vector (measured: 0.7 s at 20,000 entries without these two).
        DB::statement('CREATE INDEX IF NOT EXISTS content_entries_title_trgm_idx ON content_entries USING gin (public.konventix_unaccent("title") gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS content_entries_slug_trgm_idx ON content_entries USING gin (public.konventix_unaccent("slug") gin_trgm_ops)');
        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS content_entries_search_fts_idx ON content_entries USING gin (to_tsvector('simple', public.konventix_unaccent(left(coalesce("title", '') || ' ' || coalesce("teaser", '') || ' ' || coalesce("body", ''), 100000))))
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS content_entries_search_fts_idx');
        DB::statement('DROP INDEX IF EXISTS content_entries_title_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS content_entries_slug_trgm_idx');
    }
};
