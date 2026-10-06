<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The inbox's third state (#315): archived rows leave the feed, the page
     * and the unread count but stay reachable. Retention is unchanged — an
     * archived row ages out with the rest. The index is a plain build, not
     * CONCURRENTLY, because the migration runs inside a transaction, which
     * CONCURRENTLY forbids; the table is small enough (retention ages rows out)
     * for the brief write lock not to matter.
     */
    public function up(): void
    {
        Schema::table('messaging_notifications', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable();
            $table->index(['recipient_id', 'archived_at', 'created_at'], 'messaging_notifications_inbox_index');
        });
    }

    public function down(): void
    {
        Schema::table('messaging_notifications', function (Blueprint $table): void {
            $table->dropIndex('messaging_notifications_inbox_index');
            $table->dropColumn('archived_at');
        });
    }
};
