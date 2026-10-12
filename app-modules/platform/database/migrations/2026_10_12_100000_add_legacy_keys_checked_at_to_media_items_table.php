<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #430: `ProtectedMedia::protect()` looks for a stale public copy at the
     * old library keys of a protected item. Once that check came back clean
     * this marks the item, so the deploy-time `competition:protect-proofs`
     * costs one row read per proof on later runs, not a storage call per key.
     */
    public function up(): void
    {
        // ADD COLUMN takes an ACCESS EXCLUSIVE lock: brief once granted, but
        // it queues behind every open transaction on the table, and every
        // read and write queues behind it. Give up after 5 s rather than
        // stall the site; the migrate Job fails and can be re-run. LOCAL to
        // this migration's own transaction, so nothing else inherits it.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::table('media_items', function (Blueprint $table): void {
            $table->timestamp('legacy_keys_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('media_items', function (Blueprint $table): void {
            $table->dropColumn('legacy_keys_checked_at');
        });
    }
};
