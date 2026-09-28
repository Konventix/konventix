<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Staffing console's lifecycle columns (design §3.2, §4.6): a shift
     * can be cancelled and carries an optimistic-lock version, and an
     * assignment records the lead who placed it.
     */
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table): void {
            $table->timestamp('cancelled_at')->nullable()->after('published_at');
            // Optimistic lock for the roster's drag edits (design §4.6): every update increments it.
            $table->unsignedInteger('version')->default(1)->after('cancelled_at');
        });
        Schema::table('assignments', function (Blueprint $table): void {
            // The lead who assigned directly; null for a self-claim (design §3.2). No FK: users are Identity's (ADR-0014).
            $table->ulid('assigned_by_user_id')->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('assignments', function (Blueprint $table): void {
            $table->dropColumn('assigned_by_user_id');
        });
        Schema::table('shifts', function (Blueprint $table): void {
            $table->dropColumn(['cancelled_at', 'version']);
        });
    }
};
