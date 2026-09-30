<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The selection counts, the delete guard and the FK cascade all filter
     * `event_sponsors` by `sponsor_id` alone; the unique key leads with
     * `event_id`, so they could not use it.
     */
    public function up(): void
    {
        Schema::table('event_sponsors', function (Blueprint $table): void {
            $table->index('sponsor_id');
        });
    }

    public function down(): void
    {
        Schema::table('event_sponsors', function (Blueprint $table): void {
            $table->dropIndex(['sponsor_id']);
        });
    }
};
