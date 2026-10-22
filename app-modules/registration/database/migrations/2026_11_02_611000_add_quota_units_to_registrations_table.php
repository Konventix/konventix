<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Row tickets (#611, ADR-0090, D-REG-28): the quota units a registration
     * holds on every quota of its type when that is not its `quantity` — a
     * row ticket admits six people with quantity one and holds the ten
     * seats of its row. Null means `quantity`, so every existing row keeps
     * its meaning and nothing is backfilled; `Registration::quotaUnits()` is
     * the one reader.
     */
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->unsignedInteger('quota_units')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropColumn('quota_units');
        });
    }
};
