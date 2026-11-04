<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the visitor chose to show on the label printed at the door for one
     * admission (#655, D-BDG-03). `holder_user_id` is the holder who chose:
     * a row whose holder is no longer the admission's holder is ignored (the
     * settings reset when the holder changes) without any listener having to
     * notice the change.
     */
    public function up(): void
    {
        Schema::create('admission_badge_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('admission_id')->constrained()->cascadeOnDelete();
            $table->ulid('holder_user_id');
            // {username, name, seat, ticket_type, social_handles: bool}
            $table->json('fields');
            $table->timestamps();

            $table->unique('admission_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_badge_settings');
    }
};
