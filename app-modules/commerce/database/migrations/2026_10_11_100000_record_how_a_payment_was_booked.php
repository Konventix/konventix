<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #359: a hand-booked payment names its method (bank transfer, cash,
     * card terminal, other), an optional reference and note, and the desk
     * member who booked it. All nullable — PSP payments and every row that
     * predates this carry none of it.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('method', 16)->nullable();
            $table->string('reference', 140)->nullable();
            $table->text('note')->nullable();
            $table->ulid('booked_by_user_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex(['booked_by_user_id']);
            $table->dropColumn(['method', 'reference', 'note', 'booked_by_user_id']);
        });
    }
};
