<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Provisioning per mode (A5, #783, D-GOP-29, D-GOP-32): `none`,
     * `spawnpoint` or `catalogue`. Every mode that exists has a template, so
     * every row becomes `spawnpoint` and behaves as before; a row whose
     * template is blank (never saved by the form, which requires one) reads
     * `none`. The column defaults to `spawnpoint`: a pod of the previous
     * release saving a mode while this one rolls out still means a lease.
     *
     * Template, TTL and lead stop being required: only a Spawnpoint lease
     * has them. They keep their values for the rows that have them.
     */
    public function up(): void
    {
        Schema::table('game_ops_game_modes', function (Blueprint $table): void {
            $table->string('provisioning', 16)->default('spawnpoint')->after('team_size');
            $table->string('spawnpoint_template', 63)->nullable()->change();
            $table->integer('ttl_seconds')->nullable()->default(null)->change();
            $table->smallInteger('lead_minutes')->nullable()->default(null)->change();
        });

        DB::table('game_ops_game_modes')
            ->where(fn ($query) => $query->whereNull('spawnpoint_template')->orWhere('spawnpoint_template', ''))
            ->update(['provisioning' => 'none']);
    }

    /**
     * Back to a template, TTL and lead for every row. A mode that had none
     * gets the old columns' defaults, and its template stays blank: the old
     * code never offered a mode without one, but a blank string is a legal
     * value of the old column.
     */
    public function down(): void
    {
        DB::table('game_ops_game_modes')->whereNull('spawnpoint_template')->update(['spawnpoint_template' => '']);
        DB::table('game_ops_game_modes')->whereNull('ttl_seconds')->update(['ttl_seconds' => 7200]);
        DB::table('game_ops_game_modes')->whereNull('lead_minutes')->update(['lead_minutes' => 10]);

        Schema::table('game_ops_game_modes', function (Blueprint $table): void {
            $table->string('spawnpoint_template', 63)->nullable(false)->change();
            $table->integer('ttl_seconds')->nullable(false)->default(7200)->change();
            $table->smallInteger('lead_minutes')->nullable(false)->default(10)->change();
            $table->dropColumn('provisioning');
        });
    }
};
