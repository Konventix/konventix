<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Connect (#655, 0.38.1): when the addressee last declined the requester.
     * `responded_at` is overwritten by a later block, and the 30-day decline
     * cooldown must not be skipped by blocking the row and asking again, so the
     * decline keeps its own clock. Cleared when a new request is stored.
     */
    public function up(): void
    {
        Schema::table('community_profile_connections', function (Blueprint $table): void {
            $table->timestampTz('declined_at')->nullable();
        });

        DB::table('community_profile_connections')->where('status', 'declined')->update(['declined_at' => DB::raw('responded_at')]);
    }

    public function down(): void
    {
        Schema::table('community_profile_connections', function (Blueprint $table): void {
            $table->dropColumn('declined_at');
        });
    }
};
