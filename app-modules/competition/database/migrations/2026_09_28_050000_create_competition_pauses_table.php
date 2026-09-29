<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Non-progressing time on the board (board design §4.2, D-CMP-28): `stop`
 * windows in which no round progresses (a quiz, the opening) and `slow`
 * windows in which rounds progress at `slow_factor` of their pace (the
 * night). Event-wide; entered on the board or projected from a flagged
 * Agenda item (`agenda_item_id`, §8.2). `event_id` is a plain ULID
 * (ADR-0014).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competition_pauses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('brand_id')->index();
            $table->ulid('event_id');
            $table->string('label', 120);
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->string('kind', 8);
            $table->decimal('slow_factor', 3, 2)->nullable();
            $table->ulid('agenda_item_id')->nullable()->unique();
            $table->timestamps();

            $table->index(['event_id', 'starts_at']);
        });

        DB::statement('ALTER TABLE competition_pauses ADD CONSTRAINT competition_pauses_window CHECK (ends_at > starts_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('competition_pauses');
    }
};
