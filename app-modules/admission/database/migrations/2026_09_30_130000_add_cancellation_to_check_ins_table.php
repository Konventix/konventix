<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Undo at the door (entrance PWA design §5.4, D-ENT-06): a cancelled
     * check-in keeps its row, marked, so the audit trail says what the door
     * did and what was undone.
     *
     * The cancelling operator gets columns of its own so the scan's operator
     * (`operator_user_id`, `operator_label`) is not overwritten. No foreign
     * key on `cancelled_by_device_id`: like `actor_user_id` it is a marker
     * for the audit, and a deleted device must not take the marker with it.
     * `client_cancel_id` makes a device's retry idempotent; one scan is
     * cancelled at most once, so it lives on the row and needs no table of
     * its own. Nullable and unique per brand: Postgres allows many nulls.
     *
     * `entrance_delta_entries.kind` was created as varchar(16);
     * `check_in_cancelled` is 18 characters, so the column grows to 32.
     */
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->timestamp('cancelled_at')->nullable()->after('synced_at');
            $table->ulid('cancelled_by_device_id')->nullable()->after('cancelled_at');
            $table->ulid('cancelled_by_operator_user_id')->nullable()->after('cancelled_by_device_id');
            $table->string('cancelled_by_operator_label', 60)->nullable()->after('cancelled_by_operator_user_id');
            $table->string('client_cancel_id', 64)->nullable()->after('cancelled_by_operator_label');

            $table->unique(['brand_id', 'client_cancel_id'], 'check_ins_brand_client_cancel_unique');
            // The console log reads "this event's checkpoints, newest first".
            $table->index(['checkpoint_id', 'scanned_at'], 'check_ins_checkpoint_scanned_idx');
        });

        Schema::table('entrance_delta_entries', function (Blueprint $table): void {
            $table->string('kind', 32)->change();
        });
    }

    /**
     * Rolling back drops `cancelled_at`, so every undone check-in counts as
     * standing again (presence, re-entry and the refund block revive with it).
     */
    public function down(): void
    {
        DB::table('entrance_delta_entries')->where('kind', 'check_in_cancelled')->delete();

        Schema::table('entrance_delta_entries', function (Blueprint $table): void {
            $table->string('kind', 16)->change();
        });

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropIndex('check_ins_checkpoint_scanned_idx');
            $table->dropUnique('check_ins_brand_client_cancel_unique');
            $table->dropColumn([
                'cancelled_at',
                'cancelled_by_device_id',
                'cancelled_by_operator_user_id',
                'cancelled_by_operator_label',
                'client_cancel_id',
            ]);
        });
    }
};
