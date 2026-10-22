<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The per-event switch for names on the public seat plan (ADR-0089 §2):
 * whether the event's plan may carry the handle of a person who opted in.
 * Defaults every existing event to false — an organizer turns names on per
 * event, never the other way round.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->boolean('seat_names_public')->default(false)->after('attendee_list_visibility');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('seat_names_public');
        });
    }
};
