<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `ForgetCrewSectionCache::crewKeysOf()` looks up a person's accepted
     * assignments across every brand on each profile update (and the replay
     * of one), by `user_id` and `state`. The existing indexes lead with
     * `brand_id` or `shift_role_id`, so that lookup was a scan.
     */
    public function up(): void
    {
        Schema::table('assignments', function (Blueprint $table): void {
            $table->index(['user_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::table('assignments', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'state']);
        });
    }
};
