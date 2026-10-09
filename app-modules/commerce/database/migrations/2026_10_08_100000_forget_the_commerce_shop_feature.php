<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-0080 point 1: `commerce:shop` is no longer defined, so the values
 * brands stored for it (the Features card wrote one per brand that switched
 * it) would sit in Pennant's table forever. Nothing reads them; nothing is
 * backfilled. Data only — `down()` cannot know which brands had it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table(config('pennant.stores.database.table', 'features'))
            ->where('name', 'commerce:shop')
            ->delete();
    }

    public function down(): void
    {
        //
    }
};
