<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A brand's theme settings (D-THM-06): the default theme, the catalogue
     * themes it offers in order, and the generation a reset increments.
     * `offered_theme_ids` stays nullable — null reads as "none offered".
     */
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            $table->ulid('default_theme_id')->nullable();
            $table->json('offered_theme_ids')->nullable();
            $table->unsignedInteger('theme_generation')->default(1);

            $table->foreign('default_theme_id')->references('id')->on('themes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            $table->dropForeign(['default_theme_id']);
            $table->dropColumn(['default_theme_id', 'offered_theme_ids', 'theme_generation']);
        });
    }
};
