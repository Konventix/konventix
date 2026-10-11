<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Commerce's own read model of the admissions issued for a registration
     * (#360, ADR-0004, ADR-0037). The POS page books a payment and then
     * polls this table until the ticket exists — Commerce never reads
     * Admission's tables, it learns from `AdmissionIssued`.
     *
     * One row per admission, so replays converge. Revoked admissions are
     * deleted.
     */
    public function up(): void
    {
        Schema::create('commerce_issued_admissions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();

            // Foreign entities carried in the event payload: plain ULIDs, no FK (ADR-0014).
            $table->ulid('admission_id');
            $table->ulid('registration_id');

            // The short reference a guest reads out (XXXX-XXXX), from Admission's payload.
            $table->string('ticket_reference', 16);
            $table->timestamp('issued_at');

            $table->timestamps();

            $table->unique(['brand_id', 'admission_id']);
            $table->index(['brand_id', 'registration_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_issued_admissions');
    }
};
