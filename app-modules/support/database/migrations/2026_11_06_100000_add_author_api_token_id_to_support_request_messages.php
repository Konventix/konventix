<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who wrote a message the token API posted (#683). A null `author_user_id`
     * has always meant "the reporter" (a guest writes with no author), so a
     * token's reply cannot be stored as null: the reporter's page would show it
     * as theirs, nobody would be mailed and no escalation would stop. The token
     * is a plain ULID with no foreign key (ADR-0014), like the other actor ids.
     */
    public function up(): void
    {
        Schema::table('support_request_messages', function (Blueprint $table): void {
            $table->string('author_api_token_id', 26)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('support_request_messages', function (Blueprint $table): void {
            $table->dropColumn('author_api_token_id');
        });
    }
};
