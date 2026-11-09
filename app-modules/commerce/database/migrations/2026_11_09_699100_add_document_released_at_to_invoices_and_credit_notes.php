<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #699: when the archived document of an invoice or credit note was
     * released after its statutory retention ran out (§147 AO, ADR-0031).
     *
     * Needed because a null `document_path` otherwise means "not generated
     * yet" and the generation job would render it again: `released_at` is
     * what tells a released document apart from one still to be made. Null on
     * every existing row; nothing writes it unless the operator has switched
     * the release on (`commerce.invoice_release.enabled`). Additive only.
     */
    public function up(): void
    {
        foreach (['invoices', 'credit_notes'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->timestamp('document_released_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['invoices', 'credit_notes'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('document_released_at');
            });
        }
    }
};
