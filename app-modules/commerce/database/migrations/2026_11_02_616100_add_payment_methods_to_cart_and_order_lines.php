<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0091 point 5, D-COM-39 (#616): what a registration line allows.
     *
     * Commerce never reads `RegistrationType` (ADR-0004, ADR-0017, ADR-0066
     * point 3), so the type's payment methods, its pre-selected default and
     * its payment terms arrive as scalars on `RegistrationSettlementRequested`
     * and are snapshotted here — on the cart line `PlaceRegistrationLineInCart`
     * writes, and from there on the order line `PlaceOrderFromCart` writes,
     * the way the binding context travels. A change to the type reaches the
     * requests after it, never a line already in a cart.
     *
     * **Null `payment_methods` means "no narrowing"**: every account the brand
     * offers, and not invoice. It is what a product line carries, what a type
     * without a list of its own sends, and what every line that exists at
     * deploy time keeps — which is exactly how they settle today, so there is
     * no backfill. `terms_days` is the type's, for an invoice chosen at
     * checkout (#619); null on every line that carries no type.
     */
    public function up(): void
    {
        foreach (['cart_lines', 'order_lines'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->json('payment_methods')->nullable();
                $table->string('default_payment_method', 32)->nullable();
                $table->unsignedSmallInteger('terms_days')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['cart_lines', 'order_lines'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn(['payment_methods', 'default_payment_method', 'terms_days']);
            });
        }
    }
};
