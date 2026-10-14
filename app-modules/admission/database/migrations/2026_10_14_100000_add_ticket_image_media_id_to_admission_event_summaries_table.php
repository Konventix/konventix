<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The event's ticket image, projected from `EventCreated` /
     * `EventDetailsUpdated` next to the banner it overrides on tickets.
     */
    public function up(): void
    {
        Schema::table('admission_event_summaries', function (Blueprint $table): void {
            $table->ulid('ticket_image_media_id')->nullable()->after('banner_media_id');
        });
    }

    public function down(): void
    {
        Schema::table('admission_event_summaries', function (Blueprint $table): void {
            $table->dropColumn('ticket_image_media_id');
        });
    }
};
