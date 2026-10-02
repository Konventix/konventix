<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0077: who may fetch a media item's bytes. `library` is every item
     * that exists today (the picker's), `public` a public gallery's image
     * (served by /media, hidden from the picker), `protected` a restricted
     * gallery's image — never served by /media and never handed out as a
     * direct object URL; the gallery route checks visibility per request.
     */
    public function up(): void
    {
        Schema::table('media_items', function (Blueprint $table): void {
            $table->string('access', 16)->default('library')->index();
        });
    }

    public function down(): void
    {
        Schema::table('media_items', function (Blueprint $table): void {
            $table->dropColumn('access');
        });
    }
};
