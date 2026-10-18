<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The console dashboard's "Mails versendet" card (#504) counts sent mail
     * per brand and bucket: `brand_id`, `channel = mail`, a `sent_at` range.
     * None of the delivery log's indexes leads with that — `(brand_id,
     * created_at)` is the nearest, and `created_at` is the accept time, not
     * the send time. Bounded by the twelve-month retention (D-CPL-01).
     */
    public function up(): void
    {
        Schema::table('messaging_messages', function (Blueprint $table): void {
            $table->index(['brand_id', 'channel', 'sent_at']);
        });
    }

    public function down(): void
    {
        Schema::table('messaging_messages', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'channel', 'sent_at']);
        });
    }
};
