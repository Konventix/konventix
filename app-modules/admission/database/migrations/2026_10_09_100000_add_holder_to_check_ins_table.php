<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who held the ticket when it was scanned (#443). "Attended event X"
     * (Platform's `EventAttendance`) belongs to the person who walked in; it
     * used to be read off the admission's *current* holder, so a ticket
     * transferred after the scan took the attendance with it.
     *
     * A plain `ulid` with no foreign key: users belong to Identity
     * (ADR-0014). Existing rows are backfilled from the admission's current
     * holder — the best that is known for them. Null stays possible: a scan
     * of a ticket nobody held yet, and every rejected row.
     */
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->ulid('holder_user_id')->nullable()->after('registration_id')->index();
        });

        DB::statement('UPDATE check_ins SET holder_user_id = admissions.holder_user_id FROM admissions WHERE admissions.id = check_ins.admission_id AND check_ins.result = \'accepted\'');
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropIndex(['holder_user_id']);
            $table->dropColumn('holder_user_id');
        });
    }
};
