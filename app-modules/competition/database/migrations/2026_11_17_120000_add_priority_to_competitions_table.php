<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #790, D-CMP-63. `priority`: high / normal / low, the organizer's ranking
 * of an event's competitions. Cosmetic: only the tournament board's row
 * order reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $table): void {
            $table->string('priority', 8)->default('normal')->after('must_finish_by');
        });
    }

    public function down(): void
    {
        Schema::table('competitions', function (Blueprint $table): void {
            $table->dropColumn('priority');
        });
    }
};
