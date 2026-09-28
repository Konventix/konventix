<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Staffing's copy of the event facts it needs (design §3.1), projected
     * from Event's contract events. `event_id` is another module's key:
     * plain ULID, no FK (ADR-0014). `starts_at`/`ends_at` are UTC instants.
     */
    public function up(): void
    {
        Schema::create('staffing_event_summaries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('event_id');
            $table->string('slug')->nullable();
            $table->string('name')->nullable();
            $table->string('timezone')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('state')->nullable();
            $table->json('days')->nullable();
            $table->timestamps();
            $table->unique(['brand_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staffing_event_summaries');
    }
};
