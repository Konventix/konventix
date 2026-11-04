<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #648: when the account first had a confirmed address. `email_verified_at`
 * answers "is the address confirmed *now*" and is cleared by every address
 * change, so it cannot tell a sign-up waiting for its first confirmation from
 * an established account waiting for its new address — and the two get
 * different mail (`identity.verify-email` / `identity.welcome` for the
 * former, `identity.verify-email-change` / `identity.email-changed` for the
 * latter). Stamped once, by `User::booted()`'s saving hook, and never
 * cleared except by anonymization.
 *
 * Additive and nullable; the backfill copies `email_verified_at` for every
 * account that is confirmed today. An account that confirmed once and is
 * currently unconfirmed (an address change in flight, an undeliverable
 * mark) cannot be told apart from one that never confirmed and stays null,
 * so it keeps today's sign-up wording for the link already in flight.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('email_first_verified_at')->nullable()->after('email_verified_at');
        });

        DB::table('users')
            ->whereNotNull('email_verified_at')
            ->update(['email_first_verified_at' => DB::raw('email_verified_at')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('email_first_verified_at');
        });
    }
};
