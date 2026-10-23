<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the event was concluded, as Resources knows it (D-RES-15, ADR-0092,
     * #622): with `archived_at` and `cancelled_at` it is one of the three
     * facts that close an event for self-service seat changes
     * (`ResourceEventWindow::isClosed()`). `ProjectEventWindow::handleConcluded`
     * keeps it from `EventConcluded`; the first value stays.
     *
     * **Backfill.** An event that is closed by its state before this migration
     * is copied once from `events`, read-only (the precedent is #614's
     * `cancelled_at` and D-RES-07's `archived_at`): a window whose event is
     * `concluded`, `archived` or `cancelled` reads closed straight after the
     * deploy, whether or not the operator remembers the replay. The stored
     * timestamp is used when there is one; an event that arrived through the
     * import has none, and `updated_at` stands in for it, the same fallback
     * `EventStateAnnouncer` takes. `event:replay-details --with-state`
     * rebuilds the same facts from the contract and is idempotent against
     * them.
     */
    public function up(): void
    {
        Schema::table('resource_event_windows', function (Blueprint $table): void {
            $table->timestamp('concluded_at')->nullable();
        });

        $this->backfill();
    }

    /**
     * Public so a test can run it against rows of its own.
     */
    public function backfill(): void
    {
        if (! Schema::hasTable('events')) {
            return;
        }

        DB::statement(<<<'SQL'
            UPDATE resource_event_windows AS w
            SET concluded_at = CASE
                    WHEN w.concluded_at IS NULL AND e.state = 'concluded' THEN COALESCE(e.concluded_at, e.updated_at)
                    ELSE w.concluded_at
                END,
                archived_at = CASE
                    WHEN w.archived_at IS NULL AND e.state = 'archived' THEN COALESCE(e.archived_at, e.updated_at)
                    ELSE w.archived_at
                END,
                cancelled_at = CASE
                    WHEN w.cancelled_at IS NULL AND e.state = 'cancelled' THEN COALESCE(e.cancelled_at, e.updated_at)
                    ELSE w.cancelled_at
                END
            FROM events AS e
            WHERE e.id = w.event_id
              AND e.state IN ('concluded', 'archived', 'cancelled')
        SQL);
    }

    public function down(): void
    {
        Schema::table('resource_event_windows', function (Blueprint $table): void {
            $table->dropColumn('concluded_at');
        });
    }
};
