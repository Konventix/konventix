<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ticket's short reference ("XXXX-XXXX", the one a guest reads out at a
 * desk) beside the admission that carries it (D-CMP-45).
 *
 * The demand overview's CSV names each player's ticket, and Competition may
 * not read Admission's tables (ADR-0004). `AdmissionIssued` and
 * `AdmissionOwnershipAnnounced` already carry the reference as an additive
 * field (#360), so the presence projection keeps it. Nullable: a row
 * projected before this column existed has none until
 * `admission:announce-ownership` restates it, and the export then leaves the
 * cell empty rather than invent one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_admission_presence', function (Blueprint $table): void {
            $table->string('ticket_reference', 32)->nullable()->after('holder_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('competition_admission_presence', function (Blueprint $table): void {
            $table->dropColumn('ticket_reference');
        });
    }
};
