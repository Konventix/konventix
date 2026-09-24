<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Platform\Data\OperatorSellerData;

/**
 * `commerce:verify-invoice-documents` (#167, ADR-0070) — the restore
 * reconciliation step: proves every `Invoice`/`CreditNote` with an archived
 * document still has its file, and flags a file no row references.
 *
 * Helper names prefixed `verifyDocs*`: Pest helper functions are
 * process-global across every module's test files in one run
 * (.ai/rules/tests.md). The document fields are written by `forceFill()`
 * directly, the same way the generation jobs seal them — this file tests
 * the reconciliation, not the rendering `InvoiceDocumentTest` already
 * covers.
 */
function verifyDocsInvoice(string $path): Invoice
{
    $invoice = Invoice::factory()->create();
    $invoice->forceFill(['document_path' => $path, 'document_disk' => 'invoices'])->save();

    return $invoice;
}

function verifyDocsCreditNote(string $path): CreditNote
{
    // The credit_notes table snapshots billing_party and seller NOT NULL
    // (bookkeepingCreditNote() in BookkeepingExportTest.php carries the same
    // note); CreditNoteFactory leaves both null on purpose so a caller
    // supplies them explicitly, the way IssueCreditNote does in production.
    $creditNote = CreditNote::factory()->create([
        'billing_party' => new BillingPartyData(
            organizationName: 'Musterfirma GmbH',
            recipientName: 'Erika Musterfrau',
            email: 'e@example.test',
            addressLine: 'Musterstraße 1',
            postalCode: '18439',
            city: 'Stralsund',
            countryCode: 'DE',
            vatId: null,
        ),
        'seller' => new OperatorSellerData(
            operatorId: (string) Str::ulid(),
            legalName: 'Konventix Dev Operator e.V.',
            addressLine: 'Am Sund 1',
            postalCode: '18439',
            city: 'Stralsund',
            countryCode: 'DE',
            vatId: null,
            taxNumber: null,
            smallBusinessScheme: false,
        ),
    ]);
    $creditNote->forceFill(['document_path' => $path, 'document_disk' => 'invoices'])->save();

    return $creditNote;
}

it('passes when every document exists', function (): void {
    $this->withBrand();
    Storage::fake('invoices');

    $invoice = verifyDocsInvoice('brand/2026/INV-2026-00001.pdf');
    Storage::disk('invoices')->put($invoice->document_path, '%PDF-1.4 test invoice');

    $creditNote = verifyDocsCreditNote('brand/2026/GS-2026-00001.pdf');
    Storage::disk('invoices')->put($creditNote->document_path, '%PDF-1.4 test credit note');

    $this->artisan('commerce:verify-invoice-documents')
        ->expectsOutputToContain('2 checked, 0 missing, 0 orphan')
        ->assertSuccessful();
});

it('fails and names a missing document', function (): void {
    $this->withBrand();
    Storage::fake('invoices');

    // Sealed onto the row, but never written to the disk — the case a
    // restore that recovered the database without the bucket produces.
    $invoice = verifyDocsInvoice('brand/2026/INV-2026-00002.pdf');

    $this->artisan('commerce:verify-invoice-documents')
        ->expectsOutputToContain('1 checked, 1 missing, 0 orphan')
        // One substring for the one "Missing …" line: `expectsOutputToContain`
        // registers a Mockery expectation per substring, and a written line
        // satisfies only the first expectation that matches it — two
        // substrings from the same line leave the second one unmet
        // (pipeline 13748).
        ->expectsOutputToContain('Missing invoice '.$invoice->invoice_number.': brand/2026/INV-2026-00002.pdf')
        ->assertFailed();
});

it('reports a file no invoice references as an orphan without failing', function (): void {
    $this->withBrand();
    Storage::fake('invoices');

    $invoice = verifyDocsInvoice('brand/2026/INV-2026-00003.pdf');
    Storage::disk('invoices')->put($invoice->document_path, '%PDF-1.4 test invoice');
    Storage::disk('invoices')->put('brand/2026/stray.pdf', 'nothing references this');

    $this->artisan('commerce:verify-invoice-documents')
        ->expectsOutputToContain('1 checked, 0 missing, 1 orphan')
        ->expectsOutputToContain('brand/2026/stray.pdf')
        ->assertSuccessful();
});

it('checks credit notes too', function (): void {
    $this->withBrand();
    Storage::fake('invoices');

    // No matching file written — proves a credit note's document is
    // actually checked, not merely counted alongside invoices.
    $creditNote = verifyDocsCreditNote('brand/2026/GS-2026-00002.pdf');

    $this->artisan('commerce:verify-invoice-documents')
        ->expectsOutputToContain('1 checked, 1 missing, 0 orphan')
        ->expectsOutputToContain($creditNote->credit_note_number)
        ->assertFailed();
});
