<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Resources' read model of who may be named on a public seat plan
     * (ADR-0089 §1, ADR-0004, ADR-0065 §3): the handle and the person's
     * opt-in, projected from `UserProfileUpdated` and nothing else.
     *
     * Keyed by the account's own ULID — accounts are operator-wide
     * (ADR-0016), so there is no `brand_id`. A row exists only for a person
     * who has opted in at some point (or was erased): no row reads as "has
     * not agreed", which is every account the day this ships. `username` is
     * the handle and the only name this table holds — no display name, no
     * e-mail. `anonymized_at` makes a row a tombstone: the person was
     * erased, the handle is cleared with it (ADR-0065 §5), and no later
     * projection may bring it back.
     */
    public function up(): void
    {
        Schema::create('resource_seat_people', function (Blueprint $table): void {
            $table->ulid('user_id')->primary();
            $table->string('username')->nullable();
            $table->boolean('shows_seat_publicly')->default(false);
            $table->timestamp('anonymized_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_seat_people');
    }
};
