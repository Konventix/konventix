<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The A6 badge next to the label (#759, D-BDG-14, D-BDG-15, D-BDG-28).
 *
 * - `admission_badge_rules`: `a6_enabled` and `a6_routes` (download, entrance,
 *   batch) per level, NULL inheriting like `label_enabled`, and `a6_media_id`,
 *   the uploaded two-sided PDF, on the brand and event levels only.
 * - `admission_label_jobs.medium`: `label` (every existing job) or `a6`. The
 *   one-live-`first`-job index now holds per admission and medium, so a label
 *   and an A6 job of one visitor can both wait.
 * - `admission_label_stations.prints`: what the station's client says it can
 *   print (`["label"]`, `["label","a6"]`). NULL, which every existing station
 *   and every client up to 1.2.0 has, means labels only, so none of them ever
 *   gets an A6 job.
 *
 * Additive; nothing existing is rewritten.
 */
return new class extends Migration
{
    private const string OLD_INDEX = 'admission_label_jobs_one_live_first';

    private const string NEW_INDEX = 'admission_label_jobs_one_live_first_per_medium';

    public function up(): void
    {
        Schema::table('admission_badge_rules', function (Blueprint $table): void {
            $table->boolean('a6_enabled')->nullable();
            $table->json('a6_routes')->nullable();
            $table->ulid('a6_media_id')->nullable();
        });

        Schema::table('admission_label_jobs', function (Blueprint $table): void {
            $table->string('medium', 10)->default('label');
        });

        Schema::table('admission_label_stations', function (Blueprint $table): void {
            $table->json('prints')->nullable();
        });

        DB::statement('DROP INDEX IF EXISTS '.self::OLD_INDEX);
        DB::statement('CREATE UNIQUE INDEX '.self::NEW_INDEX." ON admission_label_jobs (admission_id, medium) WHERE kind = 'first' AND status NOT IN ('expired', 'failed')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::NEW_INDEX);
        // A6 jobs have no place in the old one-per-admission index.
        DB::table('admission_label_jobs')->where('medium', 'a6')->delete();
        DB::statement('CREATE UNIQUE INDEX '.self::OLD_INDEX." ON admission_label_jobs (admission_id) WHERE kind = 'first' AND status NOT IN ('expired', 'failed')");

        Schema::table('admission_label_stations', function (Blueprint $table): void {
            $table->dropColumn('prints');
        });

        Schema::table('admission_label_jobs', function (Blueprint $table): void {
            $table->dropColumn('medium');
        });

        Schema::table('admission_badge_rules', function (Blueprint $table): void {
            $table->dropColumn(['a6_enabled', 'a6_routes', 'a6_media_id']);
        });
    }
};
