<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where an order was settled when it was not settled here (#295).
     *
     * Purchases made in the predecessor system (Eventula) are copied into
     * Konventix by hand as paid orders, so the people who bought them keep
     * their tickets. Those sales were settled — and, where anything was
     * issued at all, invoiced — outside this instance: ADR-0058 treats them
     * as historical, and ADR-0031's gapless invoice series begins with the
     * first Konventix sale, so none of them may ever draw a number from it.
     *
     * The marker is a column the code reads, not a convention the apply
     * script keeps: `IssueInvoiceOnOrderPaid` and `IssueInvoice` refuse a
     * marked order themselves, so a replayed `OrderPaid` or a direct call
     * cannot issue a Rechnung for one however it arrives.
     *
     * `legacy_source` names the system the sale came from ("eventula");
     * non-null is what makes an order legacy. `legacy_reference` is that
     * system's own identifier for the sale ("purchase:1234"), kept so an
     * operator can trace a row back to where it came from. Both are null on
     * every order Konventix itself took.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('legacy_source')->nullable()->after('first_failed_attempt_at');
            $table->string('legacy_reference')->nullable()->after('legacy_source');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['legacy_source', 'legacy_reference']);
        });
    }
};
