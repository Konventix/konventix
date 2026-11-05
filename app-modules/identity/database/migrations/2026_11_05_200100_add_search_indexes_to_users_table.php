<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Accounts in the console search (#677, D-SRC-05): the Users list matches name, e-mail and username with a contains, so a trigram index per column serves both `ilike '%…%'` and, for the name, typos.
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
        DB::statement('CREATE INDEX IF NOT EXISTS users_name_trgm_idx ON users USING gin (public.konventix_unaccent("name") gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS users_email_trgm_idx ON users USING gin (public.konventix_unaccent("email") gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS users_username_trgm_idx ON users USING gin (public.konventix_unaccent("username") gin_trgm_ops)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_name_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS users_email_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS users_username_trgm_idx');
    }
};
