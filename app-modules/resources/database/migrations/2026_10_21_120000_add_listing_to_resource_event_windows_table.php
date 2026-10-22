<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether an event may be *named* on a public page, as Resources knows it
     * (D-RES-07, ADR-0004).
     *
     * The public seat-plan block sits on a brand page that is addressed by no
     * event, so nothing upstream has decided whether its event may be shown.
     * It owes the listing rule `/shop` owes (`Event::scopeListedPublicly()`):
     * out of `Draft`, `Public` rather than `Unlisted`, not archived. Resources
     * may not read Event's models, so it keeps the three facts itself, the
     * same shape Registration's `registration_event_summaries` took in #240:
     * `public_since` (has left `Draft`, set by `EventAnnounced` and
     * `EventPublished`, never cleared — `UnpublishEvent` returns an event to
     * `Announced`), `visibility` (`EventVisibility`'s backing string, carried
     * as a scalar on `EventCreated` and `EventDetailsUpdated`) and
     * `archived_at`. A row that was never told its visibility stays null and
     * reads as "not listed" — the safe direction.
     *
     * Backfilled once from `events`, the one-off shape the Registration
     * migrations established: a migration is deployment infrastructure, this
     * is the only place Resources reads `events`, and every later change
     * arrives through the contract events.
     */
    public function up(): void
    {
        Schema::table('resource_event_windows', function (Blueprint $table): void {
            $table->timestamp('public_since')->nullable();
            $table->string('visibility')->nullable();
            $table->timestamp('archived_at')->nullable();
        });

        DB::statement(<<<'SQL'
            UPDATE resource_event_windows AS w
            SET visibility = e.visibility,
                archived_at = e.archived_at,
                public_since = CASE WHEN e.state <> 'draft' THEN COALESCE(e.published_at, e.created_at) END
            FROM events AS e
            WHERE e.id = w.event_id
        SQL);
    }

    public function down(): void
    {
        Schema::table('resource_event_windows', function (Blueprint $table): void {
            $table->dropColumn(['public_since', 'visibility', 'archived_at']);
        });
    }
};
