<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Pauses tournaments" on a programme item (competition board design §8.2,
 * D-CMP-33): `stop` or `slow` with a pace factor. Agenda only carries the
 * flag on its events; Competition projects it into its own pauses. The flag
 * exists whether or not a brand runs Competition.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agenda_items', function (Blueprint $table): void {
            $table->string('competition_pause', 8)->nullable()->after('speaker');
            $table->decimal('competition_pause_factor', 3, 2)->nullable()->after('competition_pause');
        });
    }

    public function down(): void
    {
        Schema::table('agenda_items', function (Blueprint $table): void {
            $table->dropColumn(['competition_pause', 'competition_pause_factor']);
        });
    }
};
