<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A member's theme per brand (D-THM-07), with the brand generation it
     * was made in. A deleted theme takes its choices along — the member then
     * sees the brand default (Review Focus 5).
     */
    public function up(): void
    {
        Schema::create('user_theme_choices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            // Identity is another module — plain ULID, no FK (ADR-0014).
            $table->ulid('user_id');
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('theme_id')->constrained('themes')->cascadeOnDelete();
            $table->unsignedInteger('generation');
            $table->timestamps();

            $table->unique(['user_id', 'brand_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_theme_choices');
    }
};
