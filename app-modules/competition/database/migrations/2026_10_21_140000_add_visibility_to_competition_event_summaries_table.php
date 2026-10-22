<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the event may be *listed*, not merely reached (D-CMP-46,
     * 0.34.0): the page-builder blocks name an event's competitions on a page
     * that is addressed by no event, so they owe the listing rule
     * `tickets-for-event` owes (Registration's `2026_09_08_970000`, GitLab
     * #240) — `Unlisted` means reachable by direct link and never listed.
     *
     * The value is `EventVisibility`'s backing string, carried as a scalar on
     * `EventCreated` and `EventDetailsUpdated` (ADR-0004). Nullable, and the
     * listing scope matches `'public'` only, so a row this projection has not
     * heard about yet is hidden rather than wrongly listed.
     *
     * Backfilled once from `events`, the same one-off shape Registration's
     * migration took: a migration is deployment infrastructure, and every
     * later change arrives through the contract events
     * (`event:replay-details` re-emits them).
     */
    public function up(): void
    {
        Schema::table('competition_event_summaries', function (Blueprint $table): void {
            $table->string('visibility')->nullable()->after('state');
        });

        DB::statement(<<<'SQL'
            UPDATE competition_event_summaries AS s
            SET visibility = e.visibility
            FROM events AS e
            WHERE e.id = s.event_id
        SQL);
    }

    public function down(): void
    {
        Schema::table('competition_event_summaries', function (Blueprint $table): void {
            $table->dropColumn('visibility');
        });
    }
};
