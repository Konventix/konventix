<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whom an announcement's notification is for (#25, #102): `members`,
     * `registered` or `admitted`, the last two relative to `event_id`. An
     * announcement-only intent, like `urgency` (D-CNT-08) — Content names the
     * set, Messaging resolves it. `members` is the pre-#102 behaviour, so
     * every existing row keeps it; `CreateEntry`/`UpdateEntry` store
     * `members` on every other type.
     */
    public function up(): void
    {
        Schema::table('content_entries', function (Blueprint $table): void {
            $table->string('notification_audience', 16)->default('members')->after('mail_full_text');
        });
    }

    public function down(): void
    {
        Schema::table('content_entries', function (Blueprint $table): void {
            $table->dropColumn('notification_audience');
        });
    }
};
