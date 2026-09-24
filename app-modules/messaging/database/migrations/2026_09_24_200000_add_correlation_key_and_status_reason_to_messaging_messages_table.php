<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mail waves (#354). Three columns on the delivery log:
     *
     * `correlation_key` groups the rows of one fan-out — an announcement's
     * wave is `entry:<id>` — so the console can show one wave, summarise it,
     * and the listener can skip members who already hold a row under the key
     * (a replayed event or a re-publish never mails anyone twice). Null means
     * "not part of a wave", which every existing row and every single send
     * is. The index leads with the key: the log filter and the summary read
     * by key alone, the listener's "already sent" check by key and recipient.
     *
     * `status_reason` says why a row was refused — `preferences`,
     * `suppression_list` or `undeliverable_address`, the same code
     * `MessageSuppressed` carries — so the log answers "why not" without the
     * event stream. Null means "not refused"; refused rows written before
     * this column existed stay null too.
     *
     * `bulk` marks a row as part of a fan-out: the mail quota applies to it
     * even when it is urgent, and only the configured bulk share of each
     * window (`messaging.mail_quota.bulk_share`). False keeps meaning the
     * single send every existing row is.
     */
    public function up(): void
    {
        Schema::table('messaging_messages', function (Blueprint $table): void {
            $table->string('status_reason', 32)->nullable()->after('status');
            $table->boolean('bulk')->default(false)->after('urgent');
            $table->string('correlation_key', 64)->nullable()->after('resent_from_id');

            $table->index(['correlation_key', 'recipient_id']);
        });
    }

    public function down(): void
    {
        Schema::table('messaging_messages', function (Blueprint $table): void {
            $table->dropIndex(['correlation_key', 'recipient_id']);
            $table->dropColumn(['status_reason', 'bulk', 'correlation_key']);
        });
    }
};
