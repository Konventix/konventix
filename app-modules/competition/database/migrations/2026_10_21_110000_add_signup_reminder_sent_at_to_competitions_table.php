<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the "signup closes soon" reminder went out for this competition
 * (D-CMP-43).
 *
 * The reminder is a sweep, not an event: nothing happens at the moment it is
 * due, so the sweep has to know whether it already spoke or it would mail the
 * same captains once a minute. The stamp is the whole idempotency — one
 * reminder per competition, and so one per recipient — and it is the same
 * shape as `signup_opened_at`. It is written in the transaction that selects
 * the competition, before any mail is queued, so a second overlapping run
 * finds it set.
 *
 * Null on every existing row: the first sweep after the deploy reminds each
 * competition whose close falls inside the next 24 hours, once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $table): void {
            $table->timestamp('signup_reminder_sent_at')->nullable()->after('signup_opened_at');
        });
    }

    public function down(): void
    {
        Schema::table('competitions', function (Blueprint $table): void {
            $table->dropColumn('signup_reminder_sent_at');
        });
    }
};
