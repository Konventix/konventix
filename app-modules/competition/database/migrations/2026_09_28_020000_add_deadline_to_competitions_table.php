<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board design §4.3. `must_finish_by`: the organizer's hard end for this
 * competition, null meaning the event's end; the board measures slack
 * against it and nothing enforces it. `projected_ends_at_announced`: the
 * last projected end told to the outside through `CompetitionEndProjected`
 * (§8.3), so the tick's 15-minute threshold is checked against what was
 * last said, not against the previous computation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $table): void {
            $table->timestampTz('must_finish_by')->nullable()->after('starts_at');
            $table->timestampTz('projected_ends_at_announced')->nullable()->after('must_finish_by');
        });
    }

    public function down(): void
    {
        Schema::table('competitions', function (Blueprint $table): void {
            $table->dropColumn(['must_finish_by', 'projected_ends_at_announced']);
        });
    }
};
