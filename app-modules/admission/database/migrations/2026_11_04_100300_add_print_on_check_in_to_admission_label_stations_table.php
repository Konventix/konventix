<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #655, D-BDG-12: whether a station prints a visitor's label on their first
 * check-in. On by default, which is the behaviour every station has so far.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admission_label_stations', function (Blueprint $table): void {
            $table->boolean('print_on_check_in')->default(true)->after('rotate');
        });
    }

    public function down(): void
    {
        Schema::table('admission_label_stations', function (Blueprint $table): void {
            $table->dropColumn('print_on_check_in');
        });
    }
};
