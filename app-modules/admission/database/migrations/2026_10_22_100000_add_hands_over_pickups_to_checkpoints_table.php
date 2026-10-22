<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a door checkpoint is a pickup point (ADR-0087 point 6): its
     * devices may look up pre-ordered goods by their pickup code and hand
     * them over through Platform's `PickupHandover`. Off for every existing
     * door, so no device gains anything until an operator switches it on.
     * Not a policy of the door (the checkpoint still carries none, ADR-0033):
     * it is what the devices enrolled there are trusted with.
     */
    public function up(): void
    {
        Schema::table('checkpoints', function (Blueprint $table): void {
            $table->boolean('hands_over_pickups')->default(false)->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('checkpoints', function (Blueprint $table): void {
            $table->dropColumn('hands_over_pickups');
        });
    }
};
