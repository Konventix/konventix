<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Retries of SendQueuedMessage after a failed broadcast inserted one
     * row per attempt (#308). Keep the earliest row per envelope — it is the
     * one the recipient may already have read — and drop the rest, then make
     * a repeat impossible at the database. `message_id` is not nullable on
     * this table, so the unique index covers every row; it would still be
     * safe if it were, since Postgres allows any number of nulls under a
     * plain unique index.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            DELETE FROM messaging_notifications a
            USING messaging_notifications b
            WHERE a.message_id IS NOT NULL
              AND a.message_id = b.message_id
              AND a.id > b.id
        SQL);

        Schema::table('messaging_notifications', function (Blueprint $table): void {
            $table->unique('message_id', 'messaging_notifications_message_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('messaging_notifications', function (Blueprint $table): void {
            $table->dropUnique('messaging_notifications_message_id_unique');
        });
    }
};
