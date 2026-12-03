<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The collector number (#824): every ticket carries a running number per
     * event, "SX32 · Nr. 0042". One additive step, safe on a live table of a
     * few thousand rows:
     *
     * 1. `admissions.serial`, nullable — a row written by an older process
     *    during a rolling deploy simply has none yet, and nothing breaks on it.
     * 2. `admission_event_serials`, the per-event counter the issuing Actions
     *    lock `FOR UPDATE`. Keyed by the event (a plain ULID, ADR-0014); not a
     *    model, only `Support\NextAdmissionSerial` ever touches it.
     * 3. Existing tickets numbered per event in issue order (`created_at`, then
     *    `id`) in two set-based statements, and the counters seeded from them.
     * 4. The unique `(event_id, serial)` index, last, so the backfill never
     *    races it. Postgres lets any number of NULL serials coexist.
     */
    public function up(): void
    {
        Schema::create('admission_event_serials', function (Blueprint $table): void {
            $table->ulid('event_id')->primary();
            $table->ulid('brand_id');
            $table->unsignedInteger('last_serial')->default(0);
            $table->timestamps();
        });

        Schema::table('admissions', function (Blueprint $table): void {
            $table->unsignedInteger('serial')->nullable()->after('role');
        });

        DB::statement(<<<'SQL'
            UPDATE admissions
            SET serial = numbered.serial
            FROM (
                SELECT id, ROW_NUMBER() OVER (PARTITION BY event_id ORDER BY created_at, id) AS serial
                FROM admissions
            ) AS numbered
            WHERE admissions.id = numbered.id
        SQL);

        DB::statement(<<<'SQL'
            INSERT INTO admission_event_serials (event_id, brand_id, last_serial, created_at, updated_at)
            SELECT event_id, MAX(brand_id), MAX(serial), NOW(), NOW()
            FROM admissions
            GROUP BY event_id
        SQL);

        Schema::table('admissions', function (Blueprint $table): void {
            $table->unique(['event_id', 'serial']);
        });
    }

    public function down(): void
    {
        Schema::table('admissions', function (Blueprint $table): void {
            $table->dropUnique(['event_id', 'serial']);
            $table->dropColumn('serial');
        });

        Schema::dropIfExists('admission_event_serials');
    }
};
