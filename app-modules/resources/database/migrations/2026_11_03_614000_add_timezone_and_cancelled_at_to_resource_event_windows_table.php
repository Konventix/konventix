<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the row-seat reminders need to know about an event (#614, ADR-0090,
     * design §8) beyond the UTC instants the window already holds:
     *
     * - `timezone` — the IANA zone of the event's wall clock (ADR-0027). The
     *   reminders are due at 09:00 *there*, seven days and one day before the
     *   start, and an instant alone cannot say which calendar day that is.
     *   Projected by `ProjectEventWindow` from `EventCreated` and
     *   `EventRescheduled`, which carry it.
     * - `cancelled_at` — when the event was cancelled, from `EventCancelled`;
     *   a cancelled event is not reminded about.
     *
     * **Backfill.** The zone of an event that exists before this migration is
     * copied once from `events`, read-only (the precedent is Community's
     * event summaries); `event:replay-details` rebuilds the same facts from the
     * contract, and `--with-state` the cancellation, and is idempotent against
     * them. A window without a zone is simply not reminded about.
     */
    public function up(): void
    {
        Schema::table('resource_event_windows', function (Blueprint $table): void {
            $table->string('timezone', 64)->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });

        if (! Schema::hasTable('events')) {
            return;
        }

        DB::statement(<<<'SQL'
            UPDATE resource_event_windows
            SET timezone = events.timezone
            FROM events
            WHERE events.id = resource_event_windows.event_id
              AND resource_event_windows.timezone IS NULL
        SQL);

        if (Schema::hasColumn('events', 'cancelled_at')) {
            DB::statement(<<<'SQL'
                UPDATE resource_event_windows
                SET cancelled_at = events.cancelled_at
                FROM events
                WHERE events.id = resource_event_windows.event_id
                  AND events.cancelled_at IS NOT NULL
            SQL);
        }
    }

    public function down(): void
    {
        Schema::table('resource_event_windows', function (Blueprint $table): void {
            $table->dropColumn(['timezone', 'cancelled_at']);
        });
    }
};
