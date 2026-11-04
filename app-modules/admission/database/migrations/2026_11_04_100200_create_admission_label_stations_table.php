<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Label stations (#655, D-BDG-02): a Raspberry Pi with a label printer at
     * the entrance that pulls print jobs. Its own device class, never an
     * `EntranceDevice`: entrance devices stay PII-free (ADR-0033), a station
     * receives personal data.
     */
    public function up(): void
    {
        Schema::create('admission_label_stations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            // Another module's event: plain ULID (ADR-0014).
            $table->ulid('event_id');
            // Null: an event-wide station.
            $table->foreignUlid('checkpoint_id')->nullable()->constrained()->nullOnDelete();
            $table->string('label', 60);
            $table->string('token_hash', 64)->unique();
            $table->unsignedSmallInteger('rotate')->default(90);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->ulid('created_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['brand_id', 'event_id']);
        });

        Schema::create('admission_label_jobs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('label_station_id')->constrained('admission_label_stations')->cascadeOnDelete();
            $table->ulid('event_id');
            $table->foreignUlid('admission_id')->nullable()->constrained()->cascadeOnDelete();
            // first | reprint | test
            $table->string('kind', 16);
            // pending | fetched | printed | failed | expired
            $table->string('status', 16)->default('pending');
            // Sample fields of a `test` job (no admission behind it).
            $table->json('test_fields')->nullable();
            $table->string('failure_reason', 200)->nullable();
            $table->ulid('requested_by_user_id')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamps();

            $table->index(['label_station_id', 'status', 'created_at']);
            $table->index(['admission_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_label_jobs');
        Schema::dropIfExists('admission_label_stations');
    }
};
