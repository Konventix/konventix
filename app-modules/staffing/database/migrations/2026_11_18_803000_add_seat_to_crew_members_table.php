<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The seating category a crew member sits in at the event (#803): null
     * means none, the default. A plain ULID of Resources' category, so no FK
     * (ADR-0014). Additive and reversible.
     */
    public function up(): void
    {
        Schema::table('crew_members', function (Blueprint $table): void {
            $table->ulid('seat_resource_type_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('crew_members', function (Blueprint $table): void {
            $table->dropColumn('seat_resource_type_id');
        });
    }
};
