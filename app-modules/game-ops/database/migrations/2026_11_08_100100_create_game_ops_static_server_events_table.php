<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The events a catalogue server is assigned to (#760, D-GOP-19): the
     * players of those events, holding a live ticket, see it. A server
     * without a row here is console-only. `event_id` is a plain ULID, no
     * foreign key: Event is another module (ADR-0004, ADR-0014). The brand is
     * stored beside it so the pivot is brand-scoped like every GameOps row.
     */
    public function up(): void
    {
        Schema::create('game_ops_static_server_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('static_server_id')->constrained('game_ops_static_servers')->cascadeOnDelete();
            $table->ulid('event_id');
            $table->timestampsTz();

            $table->unique(['static_server_id', 'event_id']);
            $table->index(['brand_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ops_static_server_events');
    }
};
