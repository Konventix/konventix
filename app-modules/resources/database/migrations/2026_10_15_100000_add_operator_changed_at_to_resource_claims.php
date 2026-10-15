<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Set whenever the orga places or moves a claim's seat (#279), so the
     * console can tell an operator-set seat from the registrant's own pick.
     */
    public function up(): void
    {
        Schema::table('resource_claims', function (Blueprint $table): void {
            $table->timestamp('operator_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('resource_claims', function (Blueprint $table): void {
            $table->dropColumn('operator_changed_at');
        });
    }
};
