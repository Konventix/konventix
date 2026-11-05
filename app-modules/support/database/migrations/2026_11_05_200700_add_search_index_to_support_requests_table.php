<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The support message as full text (#677, D-SRC-05). Who may read a request is decided by the Query, not the index.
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
            CREATE INDEX IF NOT EXISTS support_requests_search_fts_idx ON support_requests USING gin (to_tsvector('simple', public.konventix_unaccent(left(coalesce("message", ''), 100000))))
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS support_requests_search_fts_idx');
    }
};
