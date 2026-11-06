<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Order billing fields in the console search (#677, D-SRC-05). `billing_party` is a `json` column, so each index is an expression on one field; the query wraps the same `->>` path (`LikeTerm::fold`).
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
            CREATE INDEX IF NOT EXISTS orders_billing_recipient_name_trgm_idx ON orders USING gin (public.konventix_unaccent(("billing_party"->>'recipientName')) gin_trgm_ops)
        SQL);
        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS orders_billing_organization_name_trgm_idx ON orders USING gin (public.konventix_unaccent(("billing_party"->>'organizationName')) gin_trgm_ops)
        SQL);
        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS orders_billing_email_trgm_idx ON orders USING gin (public.konventix_unaccent(("billing_party"->>'email')) gin_trgm_ops)
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS orders_billing_recipient_name_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS orders_billing_organization_name_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS orders_billing_email_trgm_idx');
    }
};
