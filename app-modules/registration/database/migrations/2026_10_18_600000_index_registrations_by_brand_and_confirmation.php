<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The console dashboard's "Bestätigte Tickets" card (#514) sums confirmed
     * units per brand and bucket: `brand_id`, a `confirmed_at` range, then
     * `status = confirmed`. The existing indexes lead with the registrant or
     * the event, and none has the confirmation time at all. Per-event reads
     * (the sales curve, the event desk) keep using `(event_id, status)`.
     */
    public function up(): void
    {
        // A plain CREATE INDEX takes a SHARE lock: it queues behind every open
        // transaction on the table, and every write queues behind it. Give up
        // after 5 s rather than stall the site; the migrate Job fails and can
        // be re-run. LOCAL to this migration's own transaction (Postgres runs
        // each migration in one), so nothing else inherits it.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::table('registrations', function (Blueprint $table): void {
            $table->index(['brand_id', 'confirmed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'confirmed_at']);
        });
    }
};
