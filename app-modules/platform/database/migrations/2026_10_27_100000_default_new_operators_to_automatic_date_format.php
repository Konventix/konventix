<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A new operator starts on "Automatic" (ADR-0088, D-PLT-19): dates and the
 * clock follow each reader's language until the operator picks a pattern.
 *
 * Only the column *defaults* move (and `time_format` grows from 8 to 16
 * characters, because `automatic` is nine). `SET DEFAULT` rewrites no row, so
 * an operator that exists today — whether it chose a pattern or merely never
 * touched the setting and holds the old default — keeps exactly the value it
 * has; nothing here is a data change, and an invoice already issued is not
 * affected either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operators', function (Blueprint $table): void {
            $table->string('date_format', 16)->default('automatic')->change();
            $table->string('time_format', 16)->default('automatic')->change();
        });
    }

    public function down(): void
    {
        // The old columns cannot hold the new value: whoever chose it goes
        // back to the conventions the instance printed before it existed.
        DB::table('operators')->where('date_format', 'automatic')->update(['date_format' => 'DD.MM.YYYY']);
        DB::table('operators')->where('time_format', 'automatic')->update(['time_format' => '24h']);

        Schema::table('operators', function (Blueprint $table): void {
            $table->string('date_format', 16)->default('DD.MM.YYYY')->change();
            $table->string('time_format', 8)->default('24h')->change();
        });
    }
};
