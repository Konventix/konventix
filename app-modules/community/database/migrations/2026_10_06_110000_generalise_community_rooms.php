<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec A3.3 / D-CHT-04: rooms for every subject kind. `event_id` is the
 * clock every kind's retention follows (A7.4), backfilled for event rooms
 * from their subject. `subject_closed_at` says the subject itself ended (a
 * finished match or competition) — shown and pushed, never enforced.
 * Existing lines become `web` through the column
 * default; `author_user_id` turns nullable for system lines and unlinked
 * game players; `dedupe_key` makes listener-written lines idempotent per
 * room (Postgres' unique index lets any number of NULLs through).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('community_rooms', function (Blueprint $table): void {
            $table->ulid('event_id')->nullable()->index();
            // Display and broadcast state only (controller ruling 0.21.0):
            // the subject — a match, a competition — has ended. Write
            // refusal stays the subject type's `canWrite()`; `closed_at`
            // stays the event's retention clock.
            $table->timestampTz('subject_closed_at')->nullable();
        });

        Schema::table('community_messages', function (Blueprint $table): void {
            $table->string('source', 8)->default('web');
            $table->ulid('author_user_id')->nullable()->change();
            $table->string('author_label', 64)->nullable();
            $table->string('system_kind', 40)->nullable();
            $table->json('params')->nullable();
            $table->string('dedupe_key', 64)->nullable();

            $table->unique(['room_id', 'dedupe_key']);
        });

        $this->backfillEventIds();
    }

    /**
     * Public so the backfill has a test of its own (`RoomSchemaTest`).
     */
    public function backfillEventIds(): void
    {
        DB::table('community_rooms')
            ->where('subject_type', 'event')
            ->whereNull('event_id')
            ->update(['event_id' => DB::raw('subject_id')]);
    }

    public function down(): void
    {
        DB::table('community_messages')->whereNull('author_user_id')->delete();

        Schema::table('community_messages', function (Blueprint $table): void {
            $table->dropUnique(['room_id', 'dedupe_key']);
            $table->dropColumn(['source', 'author_label', 'system_kind', 'params', 'dedupe_key']);
            $table->ulid('author_user_id')->nullable(false)->change();
        });

        Schema::table('community_rooms', function (Blueprint $table): void {
            $table->dropIndex(['event_id']);
            $table->dropColumn(['event_id', 'subject_closed_at']);
        });
    }
};
