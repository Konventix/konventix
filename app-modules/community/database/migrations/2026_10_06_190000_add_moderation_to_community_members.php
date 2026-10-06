<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A moderator's block of a profile (#110) is per person AND brand: the
     * report that caused it is brand-owned and a brand moderator may not hide
     * somebody on the operator's other brands. `community_members` is the
     * per-brand membership row, so the block lives there. The projection
     * (`ProjectCommunityMember`) names its columns and never writes these
     * three, so a replay of Identity's events cannot unhide.
     */
    public function up(): void
    {
        Schema::table('community_members', function (Blueprint $table): void {
            $table->timestamp('hidden_at')->nullable();
            // Identity's account of the moderator — plain ULID, no FK (ADR-0014).
            $table->ulid('hidden_by_user_id')->nullable();
            $table->string('hidden_reason', 255)->nullable();
            $table->index(['brand_id', 'hidden_at']);
        });
    }

    public function down(): void
    {
        Schema::table('community_members', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'hidden_at']);
            $table->dropColumn(['hidden_at', 'hidden_by_user_id', 'hidden_reason']);
        });
    }
};
