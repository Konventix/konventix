<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The competition's projected end (competition board design §8.3), from
 * `CompetitionEndProjected`: D-AGD-03's "the end is computed later"
 * delivered. Null until Competition has announced one; the block stays
 * open-ended until then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agenda_competitions', function (Blueprint $table): void {
            $table->timestampTz('ends_at')->nullable()->after('starts_at');
        });
    }

    public function down(): void
    {
        Schema::table('agenda_competitions', function (Blueprint $table): void {
            $table->dropColumn('ends_at');
        });
    }
};
