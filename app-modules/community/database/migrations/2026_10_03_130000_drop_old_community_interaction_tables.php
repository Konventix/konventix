<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Moved by the 2026_10_03_1200xx migrations (ADR-0076, D-INT-09).
        Schema::dropIfExists('community_message_reports');
        Schema::dropIfExists('community_reactions');
        Schema::dropIfExists('community_comments');
    }

    public function down(): void
    {
        // One way, like the moves before it.
    }
};
