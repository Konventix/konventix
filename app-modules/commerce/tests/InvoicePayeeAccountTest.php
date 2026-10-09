<?php

declare(strict_types=1);

use Carbon\Carbon;
use horstoeko\zugferd\ZugferdDocumentPdfReader;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Actions\IssueInvoice;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PayeeAccountData;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Documents\InvoiceDocumentRenderer;
use Konventix\Commerce\Jobs\GenerateInvoiceDocument;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * ADR-0071 point 5: a bank transfer order's Rechnung is issued at placement,
 * open, and carries the brand's bank details — snapshotted onto the row
 * (ADR-0031: the document re-renders from the snapshot, never from a live
 * settlement row the brand may edit), printed with a GiroCode, and stated
 * in the Factur-X XML as SEPA credit transfer (UNTDID 4461 code 58) with
 * payee IBAN/holder/BIC (BT-84..86), the payment reference (BT-83) and the
 * due date.
 */
function invoicePayeeOrder(): Order
{
    $order = Order::factory()->create([
        'settles_type' => 'registration',
        'total_net' => '100.00',
        'total_tax' => '19.00',
        'total_gross' => '119.00',
        'billing_party' => BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example'),
    ]);

    OrderLine::factory()->forOrder($order)->create([
        'label' => 'Wochenendticket',
        'unit_amount_net' => '100.00',
        'tax_rate' => '19.00',
        'line_net' => '100.00',
        'line_tax' => '19.00',
        'line_gross' => '119.00',
    ]);

    return $order->fresh();
}

function invoicePayeeAccount(): PayeeAccountData
{
    return PayeeAccountData::ofBankTransferDetails(new BankTransferDetailsData(
        accountHolder: 'SXLAN e.V.',
        iban: 'de89 3704 0044 0532 0130 00',
        bic: 'cobadeffxxx',
        bankName: 'Commerzbank',
        paymentWindowDays: 10,
    ));
}

function invoicePayeeIssue(Order $order, ?PaymentSnapshotData $paid = null): Invoice
{
    $seller = app(OperatorSettings::class)->sellerForBrand($order->brand_id);

    return app(IssueInvoice::class)->handle(
        $order,
        $order->billing_party,
        $seller,
        termsDays: 10,
        paid: $paid,
        payeeAccount: invoicePayeeAccount(),
        dueOn: '2026-10-08',
    );
}

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-28 10:00:00'));
});

it('snapshots the normalised payee account and the given due day on an open invoice', function (): void {
    paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();

    $invoice = invoicePayeeIssue(invoicePayeeOrder())->fresh();

    expect($invoice->payee_account)->toBeInstanceOf(PayeeAccountData::class)
        ->and($invoice->payee_account->iban)->toBe('DE89370400440532013000')
        ->and($invoice->payee_account->bic)->toBe('COBADEFFXXX')
        ->and($invoice->payee_account->ibanGrouped())->toBe('DE89 3704 0044 0532 0130 00')
        ->and($invoice->due_on->toDateString())->toBe('2026-10-08')
        ->and($invoice->isPaid())->toBeFalse();
});

it('never snapshots a payee account on an invoice issued paid', function (): void {
    paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();

    $invoice = invoicePayeeIssue(invoicePayeeOrder(), new PaymentSnapshotData(
        paidAt: now()->toIso8601String(),
        provider: 'stripe',
        paymentReference: 'pi_1',
    ))->fresh();

    expect($invoice->payee_account)->toBeNull()
        ->and($invoice->due_on->toDateString())->toBe('2026-09-28');
});

it('states SEPA credit transfer, the payee account, the reference and the due date in the XML', function (): void {
    $brand = paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();

    $invoice = invoicePayeeIssue(invoicePayeeOrder());

    (new GenerateInvoiceDocument($invoice->id, $brand->id))
        ->handle(app(InvoiceDocumentRenderer::class), app(ActionDispatcher::class));

    $bytes = Storage::disk('invoices')->get($invoice->refresh()->document_path);
    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent($bytes);

    expect($reader->firstGetDocumentPaymentMeans())->toBeTrue();
    $reader->getDocumentPaymentMeans(
        $typeCode,
        $information,
        $cardType,
        $cardId,
        $cardHolderName,
        $buyerIban,
        $payeeIban,
        $payeeAccountName,
        $payeePropId,
        $payeeBic,
    );

    expect($typeCode)->toBe('58')
        ->and($payeeIban)->toBe('DE89370400440532013000')
        ->and($payeeAccountName)->toBe('SXLAN e.V.')
        ->and($payeeBic)->toBe('COBADEFFXXX');

    $reader->getDocumentGeneralPaymentInformation($creditorReferenceId, $paymentReference);
    expect($paymentReference)->toBe($invoice->invoice_number);

    expect($reader->firstDocumentPaymentTerms())->toBeTrue();
    $reader->getDocumentPaymentTerm($description, $dueDate, $mandate);
    expect($dueDate?->format('Y-m-d'))->toBe('2026-10-08');

    $reader->getDocumentSummation($grand, $duePayable, $lineTotal, $charge, $allowance, $taxBasis, $tax, $rounding, $prepaid);
    expect($duePayable)->toEqualWithDelta(119.0, 0.001);
});

it('prints the bank details, the reference and the GiroCode on the open invoice page', function (): void {
    paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();

    $invoice = invoicePayeeIssue(invoicePayeeOrder());

    $page = view('commerce::invoices.document', [
        'invoice' => $invoice,
        'order' => Order::withoutBrandScope()->whereKey($invoice->order_id)->firstOrFail(),
        'dates' => app(OperatorDateTimeFormat::class),
        'giroCode' => 'data:image/png;base64,AAAA',
    ])->render();

    expect($page)->toContain('DE89 3704 0044 0532 0130 00')
        ->and($page)->toContain('COBADEFFXXX')
        ->and($page)->toContain('Commerzbank')
        ->and($page)->toContain('SXLAN e.V.')
        ->and($page)->toContain($invoice->invoice_number)
        ->and($page)->toContain('src="data:image/png;base64,AAAA"');
});

it('prints no transfer block on a paid invoice, and none on an open invoice without a payee', function (): void {
    paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();

    $paid = invoicePayeeIssue(invoicePayeeOrder());
    $paid->forceFill(['paid_at' => now()])->save();
    $plain = Invoice::factory()->create();

    foreach ([$paid, $plain] as $invoice) {
        $page = view('commerce::invoices.document', [
            'invoice' => $invoice,
            'order' => Order::withoutBrandScope()->whereKey($invoice->order_id)->firstOrFail(),
            'dates' => app(OperatorDateTimeFormat::class),
        ])->render();

        expect($page)->not->toContain('DE89 3704 0044 0532 0130 00')
            ->and($page)->not->toContain('data:image/png');
    }
});
