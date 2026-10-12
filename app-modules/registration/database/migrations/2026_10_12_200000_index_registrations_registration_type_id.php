<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `registrations` carried only its primary key (0.24.0 Task 6 index
     * review). `registration_type_id` is a foreign key Postgres does not
     * index by itself, read in a WHERE by the capacity and waitlist checks
     * a ticket rush runs on every submission, and the RESTRICT on a type's
     * delete scans for it too. The table grows with every registration.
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
            $table->index('registration_type_id');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropIndex(['registration_type_id']);
        });
    }
};
