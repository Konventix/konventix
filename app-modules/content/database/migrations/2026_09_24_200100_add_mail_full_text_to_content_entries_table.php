<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The editor's "send the full text by mail" switch (#354). An
     * announcement-only intent, like `urgency` (D-CNT-08): Content says the
     * text belongs in the message, Messaging decides how it gets there.
     * `CreateEntry`/`UpdateEntry` store it as false on every other type.
     */
    public function up(): void
    {
        Schema::table('content_entries', function (Blueprint $table): void {
            $table->boolean('mail_full_text')->default(false)->after('urgency');
        });
    }

    public function down(): void
    {
        Schema::table('content_entries', function (Blueprint $table): void {
            $table->dropColumn('mail_full_text');
        });
    }
};
