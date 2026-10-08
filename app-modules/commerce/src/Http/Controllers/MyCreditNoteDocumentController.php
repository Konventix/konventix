<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers;

use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Queries\MyCreditNotesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The payer's own copy of an issued credit note (ADR-0048 point 2) — mirrors
 * `MyInvoiceDocumentController`.
 *
 * Ownership is the Query's: `MyCreditNotesQuery` returns only credit notes
 * of orders whose `payer_user_id` is the signed-in person, so a note that is
 * not theirs is a 404 — a credit note has no per-render minting site that
 * has already established ownership, and `MyOrderData::ofOrder()` mints this
 * link from the same "my orders" list every payer can reach.
 *
 * `signed:relative` plus `auth` still apply: a leaked signed link would
 * otherwise be a password-less document, and a credit note carries a
 * billing address.
 *
 * Like the invoice download, this streams the sealed archive copy rather
 * than re-rendering (ADR-0031) — the payer's PDF and the one GoBD retention
 * holds are byte-identical.
 */
final class MyCreditNoteDocumentController
{
    public function __invoke(ActionDispatcher $dispatcher, string $creditNote): StreamedResponse
    {
        /** @var CreditNote $model */
        $model = $dispatcher->query(MyCreditNotesQuery::class)->findOrFail($creditNote);

        abort_if($model->document_path === null, 404, 'The credit note document has not been generated yet.');

        // The disk recorded on the row, not the currently configured one, so
        // a document archived before a storage migration still downloads
        // (ADR-0043).
        return Storage::disk((string) $model->document_disk)->download(
            $model->document_path,
            $model->credit_note_number.'.pdf',
        );
    }
}
