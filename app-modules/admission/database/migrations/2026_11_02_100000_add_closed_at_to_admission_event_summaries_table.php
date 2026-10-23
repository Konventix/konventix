<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When Admission heard the event close (D-ADM-10, ADR-0092): the instant
     * of the first of `EventConcluded`, `EventArchived` and `EventCancelled`.
     * Null while the event is open. Self-service holder changes on its
     * tickets are refused once it is set. Rows that predate the column are
     * filled by `event:replay-details --with-state`, which re-announces the
     * event's current lifecycle state.
     */
    public function up(): void
    {
        Schema::table('admission_event_summaries', function (Blueprint $table): void {
            $table->timestamp('closed_at')->nullable()->after('ticket_image_media_id');
        });
    }

    public function down(): void
    {
        Schema::table('admission_event_summaries', function (Blueprint $table): void {
            $table->dropColumn('closed_at');
        });
    }
};
