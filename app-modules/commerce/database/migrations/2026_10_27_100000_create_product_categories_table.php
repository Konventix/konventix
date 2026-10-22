<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F5a (D-COM-33): the shop's categories, a brand-owned entity of their
     * own — name, slug, position, an optional description and an optional
     * default pre-order deadline that a product may override.
     *
     * `products.category_id` is nullable on purpose: every product that
     * exists today stays uncategorised (no data is invented) and the shop
     * groups such products under one default heading at the end of the page.
     * The foreign key is within-module (ADR-0014 only forbids it across
     * modules) and deliberately *not* `ON DELETE SET NULL`: a category's
     * default deadline would silently stop applying to its products, so
     * `DeleteProductCategory` refuses while any product still belongs to it.
     *
     * The deadline is an instant (a timestamp), not an ADR-0027 event time,
     * for the reason the registration sales window gives.
     */
    public function up(): void
    {
        Schema::create('product_categories', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('slug', 80);
            $table->unsignedSmallInteger('position')->default(0);
            $table->text('description')->nullable();
            $table->timestamp('default_pre_order_deadline_at')->nullable();
            $table->timestamps();
            $table->unique(['brand_id', 'slug']);
            $table->index(['brand_id', 'position']);
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->foreignUlid('category_id')->nullable()->constrained('product_categories');
            // none | 16 | 18 — a shop hint now, the handover confirmation in F5b.
            $table->string('age_restriction', 8)->default('none');
            $table->timestamp('pre_order_deadline_at')->nullable();
            // The deposit (Pfand) per unit, net like `unit_amount_net`; null or zero means none.
            $table->decimal('deposit_net', 12, 2)->nullable();
            $table->index(['brand_id', 'category_id']);
        });

        Schema::table('product_variants', function (Blueprint $table): void {
            // Overrides the product's deposit; an explicit 0.00 means "no deposit on this variant".
            $table->decimal('deposit_net', 12, 2)->nullable();
        });

        Schema::table('cart_lines', function (Blueprint $table): void {
            // The deposit per unit as it was when the line was created, the
            // same snapshot discipline as `unit_amount_net`; null for a
            // registration line and for a product without a deposit.
            $table->decimal('deposit_net', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cart_lines', function (Blueprint $table): void {
            $table->dropColumn('deposit_net');
        });

        Schema::table('product_variants', function (Blueprint $table): void {
            $table->dropColumn('deposit_net');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'category_id']);
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn(['age_restriction', 'pre_order_deadline_at', 'deposit_net']);
        });

        Schema::dropIfExists('product_categories');
    }
};
