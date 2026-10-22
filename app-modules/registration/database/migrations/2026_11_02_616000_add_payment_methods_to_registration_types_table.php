<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0091 point 1, D-REG-32 (#616): the payment methods a type allows,
     * and the one it suggests.
     *
     * `payment_methods` is a list of `Platform\Pricing\PaymentMethodKeys`
     * (the brand's connectable providers plus `invoice`). **Empty means
     * every account the brand offers, and not invoice** — which is what
     * every `instant` type does today, so the default changes nothing.
     * `default_payment_method` is the type's own pre-selection; null leaves
     * it to the brand (#617).
     *
     * The backfill keeps every existing type exactly as it behaves: an
     * `invoice` type gets `["invoice"]`, the list `settlement` is now derived
     * from on save (ADR-0091 point 2), and every other type keeps the empty
     * list. Neither column is a frozen axis.
     */
    public function up(): void
    {
        Schema::table('registration_types', function (Blueprint $table): void {
            $table->json('payment_methods')->default('[]');
            $table->string('default_payment_method', 32)->nullable();
        });

        DB::table('registration_types')
            ->where('settlement', 'invoice')
            ->update(['payment_methods' => json_encode(['invoice'])]);
    }

    public function down(): void
    {
        Schema::table('registration_types', function (Blueprint $table): void {
            $table->dropColumn(['payment_methods', 'default_payment_method']);
        });
    }
};
