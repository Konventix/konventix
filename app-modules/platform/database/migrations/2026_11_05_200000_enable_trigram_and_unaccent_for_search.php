<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Typo-tolerant, accent-insensitive search (#677, ADR-0099 point 4,
     * D-SRC-05): `pg_trgm` for parts of words and typos, `unaccent` so "muller"
     * finds "Müller" and "weiss" finds "Weiß".
     *
     * Both extensions are trusted, so the app role may create them where it
     * owns the database (staging does). A managed Postgres may not grant that:
     * an administrator has to run the two `CREATE EXTENSION` statements once
     * before this migration, as for `btree_gist` in
     * `2026_08_12_210000_create_resources_tables.php`; `IF NOT EXISTS` then
     * lets this migration pass without the privilege.
     *
     * `unaccent()` is only STABLE (it reads a dictionary), so it cannot sit in
     * an index expression. `public.konventix_unaccent()` is the usual wrapper:
     * it pins the dictionary and declares the result IMMUTABLE. Declaring it
     * so is a promise that `unaccent.rules` stays as it is; changing the rules
     * file means rebuilding every index that uses the wrapper. Schema-qualified
     * in the body and everywhere it is called, so a role's `search_path` never
     * changes what an index means.
     *
     * Additive and reversible: `down()` drops the wrapper only. The extensions
     * stay, other things may use them and dropping them needs the privilege
     * again. The indexes that depend on the wrapper are dropped by the
     * migrations of the modules that own the tables, which run first on the
     * way down.
     */
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement('CREATE EXTENSION IF NOT EXISTS unaccent');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.konventix_unaccent(text) RETURNS text
            LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT
            AS $$ SELECT public.unaccent('public.unaccent'::regdictionary, $1) $$
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS public.konventix_unaccent(text)');
    }
};
