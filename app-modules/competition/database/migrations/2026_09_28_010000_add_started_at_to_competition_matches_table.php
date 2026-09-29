<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a match was started (board design §4.4, D-CMP-29): set by
 * `StartMatch` only — a side member, the desk, the board, later GameOps.
 * Null for a match recorded without being started; such a match contributes
 * no measured duration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_matches', function (Blueprint $table): void {
            $table->timestampTz('started_at')->nullable()->after('scheduled_at');
        });
    }

    public function down(): void
    {
        Schema::table('competition_matches', function (Blueprint $table): void {
            $table->dropColumn('started_at');
        });
    }
};
