<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a row claim's registration is still waiting for (#614, design §8):
     * the small projection the organiser's list of pending row tickets reads,
     * so it never asks Registration or Commerce.
     *
     * - `awaiting` — why the row is held without the registration being
     *   confirmed: `approval` (an organiser has not decided), `bank_transfer`
     *   or `on_site` (an unpaid deferral, ADR-0071), `invoice` (an invoice
     *   type waiting for its payment). Null once the registration is
     *   confirmed, and for a row in an ordinary cart checkout, which its
     *   30-minute clock ends by itself.
     * - `awaiting_since` — since when the claim has waited for that reason.
     * - `settlement_due_on` — the bank transfer's calendar day as Commerce
     *   announced it (ADR-0071 point 7), passed through Registration's
     *   `RegistrationAwaitingDeferredSettlement`; "overdue" is computed from
     *   it, never stored. Null for every other reason.
     *
     * Written by `HoldRowForRegistration` and `Listeners\ProjectRowClaimAwaiting`
     * only. Nothing here ever releases a row: an unpaid deferral ends by an
     * operator's hand (ADR-0071 point 7, D-RES-10).
     */
    public function up(): void
    {
        Schema::table('resource_claims', function (Blueprint $table): void {
            $table->string('awaiting', 16)->nullable();
            $table->timestamp('awaiting_since')->nullable();
            $table->date('settlement_due_on')->nullable();

            // The pending list and its attention count: one event's claims
            // that wait for something.
            $table->index(['brand_id', 'event_id', 'awaiting']);
        });
    }

    public function down(): void
    {
        Schema::table('resource_claims', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'event_id', 'awaiting']);
            $table->dropColumn(['awaiting', 'awaiting_since', 'settlement_due_on']);
        });
    }
};
