<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Queries\CreditNotesQuery;
use Konventix\Commerce\Queries\InvoicesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The archived invoice and credit-note PDFs through the token API (#744,
 * ADR-0031): the console's `InvoiceDocumentController` and
 * `CreditNoteDocumentController` over the same Queries (`ViewInvoices`). The
 * download is always the sealed archive copy, never a re-render, so what goes
 * onward is byte-identical to what GoBD retention holds. A document names its
 * buyer: a personal-data read, API only (no MCP tool, a model reads no PDF).
 */
final class DocumentApiController
{
    #[Endpoint(summary: 'Download the archived PDF of an invoice', errors: ['not_found'], file: 'application/pdf')]
    public function invoice(Request $request, string $invoice, ActionDispatcher $dispatcher): StreamedResponse
    {
        abort_unless(Str::isUlid($invoice), 404);

        /** @var Invoice $model */
        $model = $dispatcher->query(InvoicesQuery::class, [$this->brandId($request)])->whereKey($invoice)->firstOrFail();

        abort_if($model->document_path === null, 404, 'The invoice document has not been generated yet.');

        // The disk recorded on the row, not the configured one: a document archived before a storage migration still downloads (ADR-0043).
        return Storage::disk((string) $model->document_disk)->download($model->document_path, $model->invoice_number.'.pdf');
    }

    #[Endpoint(summary: 'Download the archived PDF of a credit note', errors: ['not_found'], file: 'application/pdf')]
    public function creditNote(Request $request, string $creditNote, ActionDispatcher $dispatcher): StreamedResponse
    {
        abort_unless(Str::isUlid($creditNote), 404);

        /** @var CreditNote $model */
        $model = $dispatcher->query(CreditNotesQuery::class, [$this->brandId($request)])->whereKey($creditNote)->firstOrFail();

        abort_if($model->document_path === null, 404, 'The credit note document has not been generated yet.');

        return Storage::disk((string) $model->document_disk)->download($model->document_path, $model->credit_note_number.'.pdf');
    }

    private function brandId(Request $request): string
    {
        return (string) $request->attributes->get('brand')->getKey();
    }
}
