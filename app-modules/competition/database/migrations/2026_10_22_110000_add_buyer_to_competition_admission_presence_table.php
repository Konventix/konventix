<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who bought the ticket (D-CMP-49). A booking's tickets have no holder
 * until somebody is named on them, so a person who bought their own ticket
 * and never said "this one is mine" holds nothing and cannot sign up. The
 * signup page and the join form offer them that one click — Admission's own
 * `admission.holder.store` — and to know the offer applies, Competition
 * needs to know that this person bought a ticket of the event that still
 * has no holder. Admission's `AdmissionIssued` and
 * `AdmissionOwnershipAnnounced` already carry the buyer, so the presence
 * projection keeps it beside the holder (ADR-0004). Nullable: a crew badge
 * has no buyer, and a row projected before this column existed has none
 * until `admission:announce-ownership` restates it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_admission_presence', function (Blueprint $table): void {
            $table->ulid('buyer_user_id')->nullable()->after('holder_user_id');
            $table->index(['buyer_user_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::table('competition_admission_presence', function (Blueprint $table): void {
            $table->dropIndex(['buyer_user_id', 'event_id']);
            $table->dropColumn('buyer_user_id');
        });
    }
};
