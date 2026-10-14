<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether publishing an announcement notifies anyone (in-app and the
     * mail wave). The editor decides when pressing "Publish"; a scheduled
     * entry carries the choice until `PublishScheduledEntries` takes it
     * live. True for every existing row — what they all did until now.
     * Adding a column with a constant default is metadata-only in Postgres.
     */
    public function up(): void
    {
        Schema::table('content_entries', function (Blueprint $table): void {
            $table->boolean('notify_on_publish')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('content_entries', function (Blueprint $table): void {
            $table->dropColumn('notify_on_publish');
        });
    }
};
