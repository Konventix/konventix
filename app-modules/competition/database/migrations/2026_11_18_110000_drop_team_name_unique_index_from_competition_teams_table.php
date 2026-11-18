<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #798, D-CMP-74. Visible team names are unique **within a competition**, not
 * within an event: a person's 1v1 team carries their handle in every
 * competition of the event, and a team "XYZ" in one competition blocks no
 * other "XYZ" in a third. The index `(brand_id, event_id, name)` was stricter
 * than that, so it goes; `TeamNames` checks the competition's entries where a
 * team enters and where it is renamed.
 *
 * Reversible only while the event-wide rule still holds: `down()` refuses,
 * naming a pair, when two teams of one event share a name (compared exactly,
 * as the index did), because putting the index back would fail halfway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_teams', function (Blueprint $table): void {
            $table->dropUnique(['brand_id', 'event_id', 'name']);
        });
    }

    public function down(): void
    {
        $duplicate = DB::table('competition_teams')
            ->select('event_id', 'name', DB::raw('count(*) as teams'))
            ->groupBy('brand_id', 'event_id', 'name')
            ->havingRaw('count(*) > 1')
            ->first();

        if ($duplicate !== null) {
            throw new RuntimeException(sprintf(
                'Cannot restore the unique team name per event: %d teams of event %s are called "%s". Rename them first.',
                $duplicate->teams,
                $duplicate->event_id,
                $duplicate->name,
            ));
        }

        Schema::table('competition_teams', function (Blueprint $table): void {
            $table->unique(['brand_id', 'event_id', 'name']);
        });
    }
};
