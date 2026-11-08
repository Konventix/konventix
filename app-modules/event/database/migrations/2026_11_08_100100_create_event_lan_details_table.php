<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What an event tells LAN directories beyond its dates (D-PUB-01, #757):
     * the LAN Party Publishing Standard's attendance mode, sleeping, showers,
     * alcohol, smoking, age and food policy and the three connection speeds,
     * plus the per-event "not listed in LAN directories" switch (D-PUB-02).
     * An optional record, at most one per event, not columns on every event.
     *
     * The policies are the standard's 0-15 bitsets, stored as sent (0 = not
     * arranged); the speeds are Mbps, null where the organiser says nothing.
     */
    public function up(): void
    {
        Schema::create('event_lan_details', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->boolean('not_listed')->default(false);
            $table->unsignedTinyInteger('attendance_mode')->default(0);
            $table->unsignedTinyInteger('sleeping')->default(0);
            $table->boolean('has_showers')->default(false);
            $table->unsignedTinyInteger('alcohol_policy')->default(0);
            $table->unsignedTinyInteger('smoking_policy')->default(0);
            $table->unsignedTinyInteger('age_policy')->default(0);
            $table->unsignedTinyInteger('food_policy')->default(0);
            $table->unsignedInteger('network_mbps')->nullable();
            $table->unsignedInteger('internet_mbps')->nullable();
            $table->unsignedInteger('wifi_mbps')->nullable();
            $table->timestamps();

            $table->unique('event_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_lan_details');
    }
};
