<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * D-ANA-01 (#90, ADR-0101): one Plausible site per brand. The column
     * holds the public id of the site's tracker script (`pa-…`, the name of
     * the file the dashboard issues): it only names the site and is no
     * secret. Null means "no analytics for this brand", which is every
     * existing brand after this migration.
     */
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            $table->string('analytics_script_id', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            $table->dropColumn('analytics_script_id');
        });
    }
};
