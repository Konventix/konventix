<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The person's social handles (network => handle), projected from
     * `UserProfileUpdated` for the badge label (#655, D-BDG-03): Admission may
     * not read Identity's tables (ADR-0004), so the label's handles come from
     * here. Null until `identity:replay-profiles` re-emits the profile.
     */
    public function up(): void
    {
        Schema::table('admission_people', function (Blueprint $table): void {
            $table->json('social_links')->nullable()->after('username');
        });
    }

    public function down(): void
    {
        Schema::table('admission_people', function (Blueprint $table): void {
            $table->dropColumn('social_links');
        });
    }
};
