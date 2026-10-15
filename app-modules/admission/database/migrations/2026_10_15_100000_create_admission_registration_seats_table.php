<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admission's read model of the places a registration holds without a
     * ticket binding (#103): a seat picked before the binding existed, or a
     * "+1 Tisch" extra. One row per booking (a registration can hold several),
     * projected from Resources' confirmed / released events, never read from
     * Resources' tables (ADR-0004). The attendee list shows these for a ticket
     * that has no seat of its own. Carries no personal data.
     *
     * `admission_seats` learns the category's name and the event, so the list
     * can label and filter by seat category without Resources' tables.
     */
    public function up(): void
    {
        Schema::create('admission_registration_seats', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('booking_id')->unique();
            $table->ulid('registration_id')->index();
            $table->ulid('event_id')->index();
            $table->ulid('resource_type_id')->nullable();
            $table->string('resource_type_name')->nullable();
            $table->string('place_ref', 64)->nullable();
            $table->string('place_label', 255);
            $table->timestamps();
        });

        Schema::table('admission_seats', function (Blueprint $table): void {
            $table->string('resource_type_name')->nullable()->after('resource_type_id');
        });
    }

    public function down(): void
    {
        Schema::table('admission_seats', function (Blueprint $table): void {
            $table->dropColumn('resource_type_name');
        });

        Schema::dropIfExists('admission_registration_seats');
    }
};
