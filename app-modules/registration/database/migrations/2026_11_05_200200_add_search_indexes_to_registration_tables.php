<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The registrants read model and the registration row columns the console search matches (#677, D-SRC-05).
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
        DB::statement('CREATE INDEX IF NOT EXISTS registration_registrants_display_name_trgm_idx ON registration_registrants USING gin (public.konventix_unaccent("display_name") gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS registration_registrants_email_trgm_idx ON registration_registrants USING gin (public.konventix_unaccent("email") gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS registration_registrants_username_trgm_idx ON registration_registrants USING gin (public.konventix_unaccent("username") gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS registrations_organization_name_trgm_idx ON registrations USING gin (public.konventix_unaccent("organization_name") gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS registrations_billing_recipient_name_trgm_idx ON registrations USING gin (public.konventix_unaccent("billing_recipient_name") gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS registrations_billing_email_trgm_idx ON registrations USING gin (public.konventix_unaccent("billing_email") gin_trgm_ops)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS registration_registrants_display_name_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS registration_registrants_email_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS registration_registrants_username_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS registrations_organization_name_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS registrations_billing_recipient_name_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS registrations_billing_email_trgm_idx');
    }
};
