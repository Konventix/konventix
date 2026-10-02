<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Brings `gallery_event_summaries` in line with Sponsoring's projection:
     * a row may be born from `EventRescheduled` before `EventCreated` or
     * `EventDetailsUpdated` names it, so `name` is nullable, and a row is
     * keyed by brand and event as the listener looks it up.
     */
    public function up(): void
    {
        Schema::table('gallery_event_summaries', function (Blueprint $table): void {
            $table->string('name')->nullable()->change();
            $table->dropUnique(['event_id']);
            $table->unique(['brand_id', 'event_id']);
            $table->index('event_id');
        });
    }

    public function down(): void
    {
        Schema::table('gallery_event_summaries', function (Blueprint $table): void {
            $table->dropIndex(['event_id']);
            $table->dropUnique(['brand_id', 'event_id']);
            $table->unique('event_id');
            $table->string('name')->nullable(false)->change();
        });
    }
};
