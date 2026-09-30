<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A device's lifetime and who paired it (entrance PWA design §4.2, §5.1,
     * §5.7). `expires_at` is nullable on purpose: rows that predate it keep
     * working with no expiry, and only the console — which always sets a
     * date — creates new ones. `created_by_user_id` is a plain ulid with no
     * foreign key (ADR-0014): the console user is Identity's.
     */
    public function up(): void
    {
        Schema::table('entrance_devices', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable()->after('revoked_at');
            $table->ulid('created_by_user_id')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('entrance_devices', function (Blueprint $table): void {
            $table->dropColumn(['expires_at', 'created_by_user_id']);
        });
    }
};
