<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A theme's compiled stylesheet moves from a file on the media disk into
     * its own row (ADR-0074): the application serves it from the database
     * through its cache, so no web pod needs a shared disk or a bucket for
     * it. Existing rows keep their `css_hash` and get `css` null — the
     * deploy's `themes:backfill` compiles them, and a request for one
     * compiles it on the spot (the bytes are a pure function of the theme).
     * Files already written to a media disk are left alone; nothing reads
     * them any more.
     */
    public function up(): void
    {
        Schema::table('themes', function (Blueprint $table): void {
            $table->longText('css')->nullable()->after('document');
            $table->dropColumn(['css_disk', 'css_path']);
        });
    }

    /**
     * The old columns come back empty: a rolled-back release finds no file
     * address and its backfill writes the files again.
     */
    public function down(): void
    {
        Schema::table('themes', function (Blueprint $table): void {
            $table->string('css_disk')->nullable()->after('document');
            $table->string('css_path')->nullable()->after('css_disk');
            $table->dropColumn('css');
        });
    }
};
