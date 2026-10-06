<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What lets the GameOps consumers tell a late or redelivered event from a
 * current one (spec §9.4): the session and deployment the row last heard
 * about, and the instant of the event that set its state. Plain ULID
 * columns, not foreign keys — both ids are GameOps'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_match_servers', function (Blueprint $table): void {
            $table->ulid('match_session_id')->nullable()->after('match_id');
            $table->ulid('deployment_id')->nullable()->after('match_session_id');
            $table->timestampTz('state_at')->nullable()->after('live_at');
        });
    }

    public function down(): void
    {
        Schema::table('competition_match_servers', function (Blueprint $table): void {
            $table->dropColumn(['match_session_id', 'deployment_id', 'state_at']);
        });
    }
};
