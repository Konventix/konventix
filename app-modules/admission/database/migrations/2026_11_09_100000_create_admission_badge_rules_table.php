<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who gets a badge label, and which label fields the visitor may choose
 * (#759, D-BDG-16, D-BDG-20). One row per level that overrides: the brand
 * (`brand`), a crew group of the brand (`crew`), an event (`event`), a ticket
 * type of an event (`type`) and the crew of an event (`event_crew`).
 *
 * A NULL column inherits from the level above; no row at all means today's
 * behaviour (every holder gets a label), so the deploy changes nothing until
 * the operator saves a rule. Additive: a new table, nothing rewritten.
 * `rule_key` makes a level unique without a nullable unique index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_badge_rules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('rule_key', 100);
            $table->string('scope', 20);
            $table->ulid('event_id')->nullable();
            $table->ulid('registration_type_id')->nullable();
            $table->boolean('label_enabled')->nullable();
            $table->json('fields')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'rule_key']);
            $table->index(['brand_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_badge_rules');
    }
};
