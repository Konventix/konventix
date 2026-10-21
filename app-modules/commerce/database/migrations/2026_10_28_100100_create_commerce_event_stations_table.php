<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Commerce's own read model of the stations drawn on the events' hall
     * plans (ADR-0086, ADR-0087, D-COM-25), fed by Resources'
     * `StationChanged` — Commerce never reads `resource_stations`
     * (ADR-0004). One row per station, upserted by `station_id`; the pickup
     * point of an event is its one published, active, not removed station of
     * type `pickup`. `resources:replay-stations` fills it for stations drawn
     * before this table existed.
     *
     * Foreign ids are plain ULIDs with no foreign key (ADR-0014). Nothing
     * here names a person.
     */
    public function up(): void
    {
        Schema::create('commerce_event_stations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();

            $table->ulid('station_id')->unique();
            $table->ulid('plan_id');
            $table->ulid('event_id');
            $table->string('name');
            // The `StationType` wire value as Resources sent it.
            $table->string('type', 32);
            $table->boolean('active');
            $table->boolean('published');
            $table->boolean('removed')->default(false);

            $table->timestamps();

            $table->index(['brand_id', 'event_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_event_stations');
    }
};
