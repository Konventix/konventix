<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
