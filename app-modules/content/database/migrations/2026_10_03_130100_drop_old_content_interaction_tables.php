<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Moved by 2026_10_03_120200 (ADR-0076, D-INT-09). Comment reports were
        // a counter without reporters and are discarded with the table.
        Schema::dropIfExists('content_reactions');
        Schema::dropIfExists('content_comments');
    }

    public function down(): void
    {
        // One way, like the move before it.
    }
};
