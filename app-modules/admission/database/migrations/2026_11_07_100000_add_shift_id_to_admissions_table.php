<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which shift a crew badge belongs to (#134): the key a `ShiftChanged`
     * consumer uses to move the validity window of every live crew admission
     * of that shift. Admission never reads Staffing's tables (ADR-0004), so it
     * keeps the shift's id the way it keeps `assignment_id`: a plain ULID, no
     * FK constraint (ADR-0014). Null for visitors and for crew badges issued
     * before this column existed (those keep their open window).
     */
    public function up(): void
    {
        Schema::table('admissions', function (Blueprint $table): void {
            $table->ulid('shift_id')->nullable()->after('assignment_id');

            $table->index(['brand_id', 'shift_id']);
        });
    }

    public function down(): void
    {
        Schema::table('admissions', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'shift_id']);
            $table->dropColumn('shift_id');
        });
    }
};
