<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_subject_requests', function (Blueprint $table): void {
            // The cleanup rule that opened the request on nobody's behalf (#771,
            // D-BOT-05), null for every request a person or an operator filed.
            // A request a rule opened is not acknowledged by mail: the address
            // behind it was never confirmed, so it may belong to a third party.
            $table->string('opened_by_rule', 64)->nullable()->after('reason_code');
        });
    }

    public function down(): void
    {
        Schema::table('data_subject_requests', function (Blueprint $table): void {
            $table->dropColumn('opened_by_rule');
        });
    }
};
