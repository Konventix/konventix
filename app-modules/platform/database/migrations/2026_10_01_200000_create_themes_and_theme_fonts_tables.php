<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Themes and the operator's font list (ADR-0074, theme catalogue design
     * §3). A theme is either a catalogue theme (no brand) or a brand's one
     * brand theme; the check constraint and the partial unique index hold
     * both rules in the database, not only in the Actions. The generated
     * file is addressed by `css_disk` + `css_path`, because a brand may move
     * to its own bucket (ADR-0043 point 6) and a row has to say where its
     * file is. Fonts live on the deployment's media disk, not in the
     * brand-scoped media library (plan "Resolved" 1).
     */
    public function up(): void
    {
        Schema::create('themes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('scope', 16);
            $table->foreignUlid('brand_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->json('document');
            $table->string('css_disk')->nullable();
            $table->string('css_path')->nullable();
            $table->string('css_hash', 16)->nullable();
            // Identity is another module — plain ULID, no FK (ADR-0014).
            $table->ulid('created_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['scope', 'name']);
        });

        DB::statement("ALTER TABLE themes ADD CONSTRAINT themes_scope_brand_check CHECK ((scope = 'catalogue' AND brand_id IS NULL) OR (scope = 'brand' AND brand_id IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX themes_one_brand_theme ON themes (brand_id) WHERE scope = 'brand'");

        Schema::create('theme_fonts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('display_name', 80);
            $table->string('family', 64)->index();
            $table->json('weights');
            $table->json('styles');
            $table->string('disk');
            $table->string('path');
            $table->string('file_hash', 16);
            $table->unsignedInteger('size_bytes');
            $table->ulid('uploaded_by_user_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('theme_fonts');
        Schema::dropIfExists('themes');
    }
};
