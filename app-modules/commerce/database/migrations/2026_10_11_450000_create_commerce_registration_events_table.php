<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Commerce's own read model of which event a registration belongs to
     * (#359, ruling R7, ADR-0004). It links an order to its event without
     * Commerce ever reading the `binding_context` bag (ADR-0066 D-CPL-06).
     * Fed by `RegistrationSubmitted`; `registration:announce-standing`
     * backfills it for registrations that predate it.
     */
    public function up(): void
    {
        Schema::create('commerce_registration_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();

            // Foreign entities carried in the event payload: plain ULIDs, no FK (ADR-0014).
            $table->ulid('registration_id')->unique();
            $table->ulid('event_id');

            $table->timestamps();

            $table->index(['brand_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_registration_events');
    }
};
