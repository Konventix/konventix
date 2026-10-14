<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The event's dedicated ticket image: shown on tickets (page, PDF, claim
     * mail) instead of the banner when set. Referenced by ULID with no
     * foreign key, like the banner (ADR-0035, ADR-0014); the library tracks
     * the reference through `media_usages`.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->ulid('ticket_image_media_id')->nullable()->after('banner_media_id');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('ticket_image_media_id');
        });
    }
};
