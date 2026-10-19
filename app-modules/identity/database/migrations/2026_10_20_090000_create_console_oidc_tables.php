<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Console sign-in through OIDC (#534, ADR-0083).
     *
     * `console_oidc_settings` is one row per instance (one operator per
     * instance): every column nullable, null meaning "the configuration
     * decides". The secret is `text` because it is stored encrypted.
     *
     * `console_oidc_role_mappings` says which IdP group grants which console
     * role. `role_id` and `brand_id` are plain ULIDs without a constraint:
     * `roles` is not Identity's table (ADR-0014); code ignores a mapping
     * whose role is gone. `brand_id` is derived from the role (null for an
     * operator role).
     *
     * `console_oidc_role_grants` records the roles this mechanism granted,
     * so a later sign-in revokes only those and never a role an operator
     * assigned by hand. `user_id` is Identity's own table and carries a real
     * foreign key.
     */
    public function up(): void
    {
        Schema::create('console_oidc_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->boolean('enabled')->nullable();
            $table->boolean('enforce')->nullable();
            $table->string('issuer')->nullable();
            $table->string('client_id')->nullable();
            $table->text('client_secret')->nullable();
            $table->string('scopes')->nullable();
            $table->string('button_label')->nullable();
            $table->string('groups_claim')->nullable();
            $table->timestamps();
        });

        Schema::create('console_oidc_role_mappings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('group');
            $table->ulid('role_id')->index();
            $table->ulid('brand_id')->nullable();
            $table->timestamps();

            $table->unique(['group', 'role_id']);
        });

        Schema::create('console_oidc_role_grants', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->ulid('role_id');
            $table->ulid('brand_id')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('console_oidc_role_grants');
        Schema::dropIfExists('console_oidc_role_mappings');
        Schema::dropIfExists('console_oidc_settings');
    }
};
