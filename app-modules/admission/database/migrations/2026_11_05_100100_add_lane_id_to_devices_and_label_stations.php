<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #655, D-BDG-13: a scanner and a label station may each stand on one lane of
 * their checkpoint. Null is today's behaviour (the whole checkpoint). Deleting
 * a lane releases them back to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entrance_devices', function (Blueprint $table): void {
            $table->foreignUlid('lane_id')->nullable()->after('checkpoint_id')
                ->constrained('admission_checkpoint_lanes')->nullOnDelete();
        });

        Schema::table('admission_label_stations', function (Blueprint $table): void {
            $table->foreignUlid('lane_id')->nullable()->after('checkpoint_id')
                ->constrained('admission_checkpoint_lanes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('admission_label_stations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('lane_id');
        });

        Schema::table('entrance_devices', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('lane_id');
        });
    }
};
