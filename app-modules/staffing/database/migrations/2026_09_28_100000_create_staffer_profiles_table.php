<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Staffing's people read model (design §3.1). Keyed by the account's own
     * ULID and deliberately not brand-owned: accounts are operator-global
     * (ADR-0016) and Identity's profile event carries no brand. Membership
     * per brand is `staffer_memberships`.
     */
    public function up(): void
    {
        Schema::create('staffer_profiles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('display_name');
            $table->string('username')->nullable();
            $table->string('email');
            $table->boolean('listed')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staffer_profiles');
    }
};
