<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0073 point 6: which entity an external system's identifier became.
     * `brand_id` is a plain column, not a FK — operator-wide entities have
     * none. Postgres treats NULLs as distinct in a unique index, so the
     * partial index below makes (source, type, reference) unique for them.
     */
    public function up(): void
    {
        Schema::create('external_references', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('brand_id')->nullable();
            $table->string('source', 32);
            $table->string('entity_type', 64);
            $table->string('reference', 191);
            $table->ulid('entity_id');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['source', 'brand_id', 'entity_type', 'reference']);
            $table->index(['entity_type', 'entity_id']);
        });

        DB::statement('CREATE UNIQUE INDEX external_references_operator_unique ON external_references (source, entity_type, reference) WHERE brand_id IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('external_references');
    }
};
