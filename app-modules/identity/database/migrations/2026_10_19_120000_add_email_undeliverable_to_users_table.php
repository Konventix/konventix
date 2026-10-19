<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #529: the address on an account no longer arrives (a hard bounce, or an
 * operator who knows it). Identity owns the state; Messaging only tells it
 * through the suppression events and Identity never reads that table
 * (ADR-0004). `timestamp`, like `email_verified_at`; the reason is a short
 * code (`Profile\UndeliverableReason`), the operator's free text lives in the
 * audit entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('email_undeliverable_at')->nullable()->after('email_verified_at');
            $table->string('email_undeliverable_reason', 32)->nullable()->after('email_undeliverable_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['email_undeliverable_at', 'email_undeliverable_reason']);
        });
    }
};
