<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a device subscription was made (#485). A push subscription and its
     * service worker belong to one origin, so a browser signed in on a brand
     * host and on the admin host holds two endpoints — and every message went
     * to both. `host` is the request host at subscribe time; `brand_id` is the
     * brand that host resolved to, null on the admin host. `device_key` is a
     * SHA-256 of the browser's user agent — not the agent itself — so the
     * channel can tell "same browser, two origins" from "two devices" and
     * still reach every device once. Rows from before these columns are null
     * on all three and keep receiving everything until the browser
     * re-registers them.
     */
    public function up(): void
    {
        Schema::table('messaging_push_subscriptions', function (Blueprint $table): void {
            $table->string('host', 255)->nullable()->after('content_encoding');
            $table->ulid('brand_id')->nullable()->after('host');
            $table->string('device_key', 64)->nullable()->after('brand_id');
        });
    }

    public function down(): void
    {
        Schema::table('messaging_push_subscriptions', function (Blueprint $table): void {
            $table->dropColumn(['host', 'brand_id', 'device_key']);
        });
    }
};
