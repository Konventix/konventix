<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The door phase of a registration type (#823): from `door_starts_at` on,
     * a fresh booking pays `door_fee_net` more per unit and sees only
     * `door_payment_methods` (when the list is not empty) — the "Abendkasse"
     * as a phase of the offer instead of a second type with a higher price.
     *
     * `door_starts_at` is an instant like `sales_start` (a zone-less
     * timestamp holding UTC), not an ADR-0027 wall-clock time. All three are
     * null for every existing type, which means "no door phase". Additive and
     * reversible.
     */
    public function up(): void
    {
        Schema::table('registration_types', function (Blueprint $table): void {
            $table->timestamp('door_starts_at')->nullable();
            $table->decimal('door_fee_net', 10, 2)->nullable();
            $table->json('door_payment_methods')->default('[]');
        });
    }

    public function down(): void
    {
        Schema::table('registration_types', function (Blueprint $table): void {
            $table->dropColumn(['door_starts_at', 'door_fee_net', 'door_payment_methods']);
        });
    }
};
