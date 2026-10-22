<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admission's own read model of the stations drawn on the events' hall
     * plans (ADR-0086 point 4, D-ADM-09, #620), fed by Resources'
     * `StationChanged` — Admission never reads `resource_stations`
     * (ADR-0004). One row per station, and the row's `id` **is** the station's
     * id: the primary key is the only key, so a lookup, an upsert and a rival
     * insert all meet on the same value and a second row for one station is
     * impossible (the #589/#605 lesson: a read narrower or wider than the
     * unique key inserts a duplicate). `resources:replay-stations` fills it for
     * stations drawn before this table existed. A removed station keeps its row
     * with `removed` set, so a checkpoint bound to it can say "no longer on the
     * plan" instead of "unknown".
     *
     * Foreign ids are plain ULIDs with no foreign key (ADR-0014). Nothing here
     * names a person.
     */
    public function up(): void
    {
        Schema::create('admission_event_stations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();

            $table->ulid('event_id');
            $table->ulid('plan_id');
            $table->string('name');
            // The `StationType` wire value as Resources sent it.
            $table->string('type', 32);
            $table->boolean('active');
            $table->boolean('published');
            $table->boolean('removed')->default(false);

            $table->timestamps();

            $table->index(['brand_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_event_stations');
    }
};
