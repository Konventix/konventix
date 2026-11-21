<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marks a registration type as an add-on (#821): an extra such as "+1
     * Tisch" that grants no ticket and is booked only by somebody with an own
     * registration of the same event; the shop lists it below the tickets and
     * "my registrations" as an extra. False for every existing type. Additive
     * and reversible.
     */
    public function up(): void
    {
        Schema::table('registration_types', function (Blueprint $table): void {
            $table->boolean('is_addon')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('registration_types', function (Blueprint $table): void {
            $table->dropColumn('is_addon');
        });
    }
};
