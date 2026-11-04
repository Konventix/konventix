<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #655, label-station#3: the last status report of a station's client (its
 * version and its printer's state). Additive and nullable: a station whose
 * client never reports, or that has not yet, simply has none. Only the latest
 * report is kept, no history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admission_label_stations', function (Blueprint $table): void {
            $table->string('client_version', 40)->nullable()->after('last_seen_at');
            $table->string('printer_state', 16)->nullable()->after('client_version');
            $table->unsignedInteger('labels_remaining')->nullable()->after('printer_state');
            $table->string('status_detail', 200)->nullable()->after('labels_remaining');
            $table->timestamp('status_reported_at')->nullable()->after('status_detail');
        });
    }

    public function down(): void
    {
        Schema::table('admission_label_stations', function (Blueprint $table): void {
            $table->dropColumn(['client_version', 'printer_state', 'labels_remaining', 'status_detail', 'status_reported_at']);
        });
    }
};
