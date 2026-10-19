<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #533 (ADR-0082): which sign-in provider a brand offers for sign-up, log-in
 * and linking, and the operator's provider credentials.
 *
 * One row with `brand_id = null` per provider is the operator's (one operator
 * per instance); a row with a brand id overrides it for that brand. A null
 * switch inherits. `brand_id` is a plain ULID without a foreign key: `brands`
 * is Platform's table (ADR-0014). The credential columns are written on the
 * operator row only; `client_secret` and `api_key` are ciphertext (`encrypted`
 * cast), hence `text`.
 *
 * `UNIQUE NULLS NOT DISTINCT` by hand, as in `policies` and `retention_rules`:
 * a plain unique index treats every NULL as distinct and would let two
 * operator rows for one provider exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_provider_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('brand_id')->nullable();
            $table->string('provider', 32);
            $table->boolean('signup')->nullable();
            $table->boolean('login')->nullable();
            $table->boolean('link')->nullable();
            $table->string('client_id')->nullable();
            $table->text('client_secret')->nullable();
            $table->text('api_key')->nullable();
            $table->timestamps();
        });

        DB::statement(
            'ALTER TABLE social_provider_settings ADD CONSTRAINT social_provider_settings_brand_id_provider_unique
             UNIQUE NULLS NOT DISTINCT (brand_id, provider)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('social_provider_settings');
    }
};
