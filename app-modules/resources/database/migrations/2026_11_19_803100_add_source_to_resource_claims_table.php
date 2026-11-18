<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a seat claim came from (#803 follow-up): `crew_seat` for the claim
     * behind a crew member's system-managed seat registration, set from the
     * `source` Registration adds to that grant's payload; null for every
     * other claim. The crew ticket looks its seat up through it. Additive.
     */
    public function up(): void
    {
        Schema::table('resource_claims', function (Blueprint $table): void {
            $table->string('source', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('resource_claims', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
