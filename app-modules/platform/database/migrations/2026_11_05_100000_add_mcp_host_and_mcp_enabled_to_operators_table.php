<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * D-MCP-06 (ADR-0096): the MCP server answers on its own host per
     * operator, set at install like `admin_host` and `api_host`, and the
     * operator switches it on. Both columns default to "nothing reachable":
     * no host, switch off. This migration never turns MCP on for an
     * existing operator — it only adds the two columns.
     */
    public function up(): void
    {
        Schema::table('operators', function (Blueprint $table): void {
            $table->string('mcp_host')->nullable()->unique()->after('api_host');
            $table->boolean('mcp_enabled')->default(false)->after('api_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('operators', function (Blueprint $table): void {
            $table->dropUnique(['mcp_host']);
            $table->dropColumn(['mcp_host', 'mcp_enabled']);
        });
    }
};
