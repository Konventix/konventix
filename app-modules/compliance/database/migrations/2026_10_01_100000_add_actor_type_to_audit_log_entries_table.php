<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0073: an audit entry's actor is a user, an API token or a named
     * system actor. `actor_user_id` stays for users (and every existing row);
     * `actor_id` names any actor, `on_behalf_of_user_id` a token's issuer.
     */
    public function up(): void
    {
        Schema::table('audit_log_entries', function (Blueprint $table): void {
            $table->string('actor_type', 16)->default('user')->after('actor_user_id');
            $table->string('actor_id', 64)->nullable()->after('actor_type');
            $table->ulid('on_behalf_of_user_id')->nullable()->after('actor_id');
            $table->index(['actor_type', 'actor_id']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_log_entries', function (Blueprint $table): void {
            $table->dropIndex(['actor_type', 'actor_id']);
            $table->dropColumn(['actor_type', 'actor_id', 'on_behalf_of_user_id']);
        });
    }
};
