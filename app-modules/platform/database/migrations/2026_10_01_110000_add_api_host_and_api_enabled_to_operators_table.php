<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0073: the token API answers on its own host per operator, set at
     * install like admin_host and not editable in the console; the operator
     * can switch the API off.
     */
    public function up(): void
    {
        Schema::table('operators', function (Blueprint $table): void {
            $table->string('api_host')->nullable()->unique()->after('admin_host');
            $table->boolean('api_enabled')->default(true)->after('signups_open');
        });
    }

    public function down(): void
    {
        Schema::table('operators', function (Blueprint $table): void {
            $table->dropUnique(['api_host']);
            $table->dropColumn(['api_host', 'api_enabled']);
        });
    }
};
