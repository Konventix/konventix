<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #657, D-LCK-01..05: the door client's own PIN lock. The PIN is optional per
 * device; only a salt, an iteration count and a PBKDF2 hash are stored (never
 * the PIN), and all three are null for a device without one. The idle time
 * is in minutes, 0 meaning "never locks by itself"; 5 is the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entrance_devices', function (Blueprint $table): void {
            $table->string('lock_pin_salt', 64)->nullable()->after('expires_at');
            $table->string('lock_pin_hash', 128)->nullable()->after('lock_pin_salt');
            $table->unsignedInteger('lock_pin_iterations')->nullable()->after('lock_pin_hash');
            $table->unsignedSmallInteger('lock_idle_minutes')->default(5)->after('lock_pin_iterations');
        });
    }

    public function down(): void
    {
        Schema::table('entrance_devices', function (Blueprint $table): void {
            $table->dropColumn(['lock_pin_salt', 'lock_pin_hash', 'lock_pin_iterations', 'lock_idle_minutes']);
        });
    }
};
