<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Coupons (ADR-0079, spec §4): a discount, what it applies to, who may
     * use it, its codes, its uses, the per-line allowances an order carries
     * and the codes a cart holds.
     *
     * Every table carries `brand_id` (ADR-0010). Ids that point into other
     * modules — `coupon_targets.target_id` (events, registration types),
     * `coupon_audiences.event_id`, `coupon_codes.owner_user_id`,
     * `coupon_redemptions.payer_user_id`/`registration_id`/
     * `waitlist_entry_id`/`released_by_user_id` — are plain ULIDs without a
     * foreign key (ADR-0014). Commerce's own rows are real foreign keys.
     *
     * `coupon_codes` holds codes uppercase (`CouponCode::normalize()`), so
     * the brand-wide unique index is the whole "one code, one coupon" rule.
     * `coupon_codes_one_per_owner` is partial: shared codes carry no owner,
     * and re-issuing a coupon to an account that already holds it must be
     * refused by the database, not by a read-then-write (spec §9 issuing).
     */
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('kind', 32);
            // Percent as 0–100; an amount in the line's price basis otherwise.
            $table->decimal('value', 12, 2);
            $table->boolean('combinable')->default(false);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->decimal('min_order_gross', 12, 2)->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('max_uses_per_person')->nullable();
            $table->unsignedInteger('max_units_per_order')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['brand_id', 'archived_at']);
        });

        Schema::create('coupon_targets', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('coupon_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->ulid('target_id');
            $table->timestamps();
            $table->unique(['coupon_id', 'kind', 'target_id']);
            $table->index(['kind', 'target_id']);
        });

        Schema::create('coupon_audiences', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('coupon_id')->constrained()->cascadeOnDelete();
            $table->string('rule', 32);
            $table->ulid('event_id');
            $table->timestamps();
            $table->unique(['coupon_id', 'rule', 'event_id']);
        });

        Schema::create('coupon_codes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('coupon_id')->constrained()->cascadeOnDelete();
            $table->string('code', 64);
            $table->ulid('owner_user_id')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
            $table->unique(['brand_id', 'code']);
            $table->index('owner_user_id');
            $table->index('coupon_id');
        });
        DB::statement('CREATE UNIQUE INDEX coupon_codes_one_per_owner ON coupon_codes (coupon_id, owner_user_id) WHERE owner_user_id IS NOT NULL');

        Schema::create('coupon_redemptions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('coupon_id')->constrained();
            $table->foreignUlid('coupon_code_id')->constrained();
            $table->ulid('payer_user_id');
            $table->string('state', 16);
            $table->foreignUlid('order_id')->nullable()->constrained();
            $table->ulid('registration_id')->nullable();
            $table->ulid('waitlist_entry_id')->nullable();
            $table->decimal('discount_net', 10, 2)->default(0);
            $table->decimal('discount_gross', 10, 2)->default(0);
            $table->string('currency', 3);
            $table->string('released_reason', 64)->nullable();
            $table->ulid('released_by_user_id')->nullable();
            $table->timestamp('spent_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->index(['coupon_id', 'state']);
            $table->index(['coupon_code_id', 'state']);
            $table->index(['coupon_id', 'payer_user_id', 'state']);
            $table->index(['order_id', 'state']);
            $table->index('registration_id');
            $table->index('waitlist_entry_id');
        });

        Schema::create('order_line_discounts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('order_line_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('coupon_redemption_id')->constrained();
            $table->decimal('discount_net', 10, 2);
            $table->decimal('discount_gross', 10, 2);
            $table->timestamps();
            $table->unique(['order_line_id', 'coupon_redemption_id']);
            $table->index('coupon_redemption_id');
        });

        Schema::create('cart_coupon_codes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('cart_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('coupon_code_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->timestamps();
            $table->unique(['cart_id', 'coupon_code_id']);
            $table->index('coupon_code_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_coupon_codes');
        Schema::dropIfExists('order_line_discounts');
        Schema::dropIfExists('coupon_redemptions');
        DB::statement('DROP INDEX IF EXISTS coupon_codes_one_per_owner');
        Schema::dropIfExists('coupon_codes');
        Schema::dropIfExists('coupon_audiences');
        Schema::dropIfExists('coupon_targets');
        Schema::dropIfExists('coupons');
    }
};
