<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0091 point 3, D-COM-37 (#617): the brand's default payment method,
     * the one the checkout ticks in advance when nothing narrower has an
     * opinion. A provider key (`stripe`, `mollie`, `unzer`, `bank_transfer`,
     * `on_site`) — never `invoice`, which is a route of the order and not
     * something a brand can prefer for everything it sells — validated by
     * `CommerceBrandSettingsData`, not by the database.
     *
     * Null (the default for every brand that exists at deploy time) means no
     * preference: the checkout ticks the first method it offers. The value
     * is not a foreign key on purpose — disconnecting the account leaves the
     * value in place and it simply stops matching until the provider is
     * connected again.
     */
    public function up(): void
    {
        Schema::table('commerce_brand_settings', function (Blueprint $table): void {
            $table->string('default_payment_method', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('commerce_brand_settings', function (Blueprint $table): void {
            $table->dropColumn('default_payment_method');
        });
    }
};
