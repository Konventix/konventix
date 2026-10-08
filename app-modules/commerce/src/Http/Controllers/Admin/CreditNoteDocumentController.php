<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Queries\CreditNotesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams the archived ZUGFeRD document for an issued credit note
 * (ADR-0031, ADR-0048 point 2) — mirrors `InvoiceDocumentController`. The
 * credit note comes from `CreditNotesQuery` (capability `ViewOrders`, the
 * permission the order page's credit-note list is gated on, since Commerce
 * has no separate "view credit notes" capability; the ADR-0015 conversion
 * moves it to `ViewInvoices` in its permission task), narrowed to the
 * console scope: a credit note of another brand answers 404.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class CreditNoteDocumentController
{
    public function download(string $creditNote, ActionDispatcher $dispatcher, ConsoleScope $scope): StreamedResponse
    {
        /** @var CreditNote $model */
        $model = $dispatcher->query(CreditNotesQuery::class, $scope->brandIds())->findOrFail($creditNote);

        abort_if($model->document_path === null, 404, 'The credit note document has not been generated yet.');

        // The disk recorded on the row, not the currently configured one: a
        // document archived before a storage migration still downloads
        // (ADR-0043).
        return Storage::disk((string) $model->document_disk)->download(
            $model->document_path,
            $model->credit_note_number.'.pdf',
        );
    }
}
