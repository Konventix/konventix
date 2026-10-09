<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers;

use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Queries\MyInvoicesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The payer's own copy of an issued invoice.
 *
 * Two factors, since the ADR-0015 conversion (spec §5.1): the signature on
 * the URL (minted by `RegistrationSettlementData::ofOrder()` during a render
 * that has established ownership, and expiring) **and** ownership, enforced
 * by `MyInvoicesQuery` — only invoices of the signed-in person's own orders
 * exist for this controller, so a signed link forwarded to anyone else
 * answers 404, exactly like the credit-note download beside it. Before the
 * conversion the signature was the only gate and any signed-in account on
 * the brand could open a forwarded link; the reason (Commerce cannot ask
 * Registration who owns an invoice, ADR-0004) never applied, because the
 * order's payer is Commerce's own column (ADR-0044).
 *
 * `auth` still applies: a signed link that leaked would otherwise be a
 * password-less document, and an invoice carries a billing address.
 *
 * Like the operator's download, this streams the sealed archive copy rather
 * than re-rendering (ADR-0031) — the registrant's PDF and the one GoBD
 * retention holds are byte-identical.
 */
final class MyInvoiceDocumentController
{
    public function __invoke(ActionDispatcher $dispatcher, string $invoice): StreamedResponse
    {
        /** @var Invoice $model */
        $model = $dispatcher->query(MyInvoicesQuery::class)->findOrFail($invoice);

        abort_if($model->document_path === null, 404, 'The invoice document has not been generated yet.');

        // The disk recorded on the row, not the currently configured one, so
        // a document archived before a storage migration still downloads
        // (ADR-0043).
        return Storage::disk((string) $model->document_disk)->download(
            $model->document_path,
            $model->invoice_number.'.pdf',
        );
    }
}
