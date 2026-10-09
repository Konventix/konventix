<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Queries\InvoicesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams the archived ZUGFeRD document for an issued invoice (ADR-0031).
 * The download is always the sealed archive copy — never a re-render — so
 * what the operator sends onward is byte-identical to what GoBD retention
 * holds. Dispatcher-only (ADR-0015): the invoice comes from `InvoicesQuery`
 * (the `ViewInvoices` check, then the console scope), so an invoice of
 * another brand answers 404.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class InvoiceDocumentController
{
    public function download(string $invoice, ActionDispatcher $dispatcher, ConsoleScope $scope): StreamedResponse
    {
        /** @var Invoice $model */
        $model = $dispatcher->query(InvoicesQuery::class, $scope->brandIds())->findOrFail($invoice);

        abort_if($model->document_path === null, 404, 'The invoice document has not been generated yet.');

        // The disk recorded on the row, not the currently configured one: a
        // document archived before a storage migration still downloads
        // (ADR-0043).
        return Storage::disk((string) $model->document_disk)->download(
            $model->document_path,
            $model->invoice_number.'.pdf',
        );
    }
}
