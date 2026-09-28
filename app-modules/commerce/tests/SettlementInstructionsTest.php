<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Actions\IssueInvoice;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PayeeAccountData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * ADR-0071 points 5 and 6, spec §5: one answer to "what does this payer
 * need to pay this order" for the order page, the mails and the reversal
 * mail — so they can never name two different accounts or references.
 */
function instructionsOrder(string $gross = '119.00', string $currency = 'EUR'): Order
{
    return Order::factory()->create([
        'status' => OrderStatus::Pending,
        'total_net' => '100.00',
        'total_tax' => '19.00',
        'total_gross' => $gross,
        'currency' => $currency,
        'settlement_due_on' => '2026-10-08',
        'billing_party' => BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example'),
    ])->fresh();
}

it('tells a bank transfer payer the account, amount, deadline and the order reference while no invoice exists', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = instructionsOrder();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);

    $data = app(SettlementInstructions::class)->bankTransferFor($order);

    expect($data)->not->toBeNull()
        ->and($data->accountHolder)->toBe('SXLAN e.V.')
        ->and($data->iban)->toBe('DE89370400440532013000')
        ->and($data->ibanGrouped)->toBe('DE89 3704 0044 0532 0130 00')
        ->and($data->bic)->toBe('COBADEFFXXX')
        ->and($data->bankName)->toBe('Commerzbank')
        ->and($data->amount)->toBe('119.00')
        ->and($data->currency)->toBe('EUR')
        ->and($data->dueOn)->toBe('2026-10-08')
        ->and($data->purpose)->toBe(SettlementInstructions::orderReference($order))
        ->and($data->purpose)->toBe(strtoupper(substr($order->id, -8)))
        ->and($data->purposeIsInvoiceNumber)->toBeFalse();
});

it('prefers the invoice snapshot and its number once the invoice exists, even after the brand edits its row', function (): void {
    paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = instructionsOrder();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);
    $invoice = app(IssueInvoice::class)->handle(
        $order,
        $order->billing_party,
        app(OperatorSettings::class)->sellerForBrand($order->brand_id),
        termsDays: 7,
        payeeAccount: PayeeAccountData::ofBankTransferDetails(BankTransferDetailsData::ofDetails($account->details)),
        dueOn: '2026-10-08',
    );

    $account->forceFill(['details' => array_merge($account->details, ['iban' => 'GB82WEST12345698765432'])])->save();

    $data = app(SettlementInstructions::class)->bankTransferFor($order->fresh());

    expect($data->iban)->toBe('DE89370400440532013000')
        ->and($data->purpose)->toBe($invoice->invoice_number)
        ->and($data->purposeIsInvoiceNumber)->toBeTrue();
});

it('answers nothing for an order that does not await a bank transfer', function (): void {
    $this->withBrand();
    $door = SettlementAccount::factory()->onSite()->create();
    $onSite = instructionsOrder();
    deferredPendingPayment($onSite, SettlementAccount::PROVIDER_ON_SITE, $door);
    $hosted = instructionsOrder();
    Payment::factory()->create(['order_id' => $hosted->id, 'provider' => 'stripe']);
    $orphan = instructionsOrder();
    deferredPendingPayment($orphan);

    $instructions = app(SettlementInstructions::class);

    expect($instructions->bankTransferFor($onSite))->toBeNull()
        ->and($instructions->bankTransferFor($hosted))->toBeNull()
        // A pending transfer row with no settlement account behind it has
        // no account to name: no block rather than an empty one.
        ->and($instructions->bankTransferFor($orphan))->toBeNull();
});

it('tells an on-site payer the amount, the reference to give at the desk and the brand\'s note', function (): void {
    $this->withBrand();
    $door = SettlementAccount::factory()->onSite('Kasse im Foyer, ab 16 Uhr.')->create();
    $order = instructionsOrder();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_ON_SITE, $door);

    $data = app(SettlementInstructions::class)->onSiteFor($order);

    expect($data->amount)->toBe('119.00')
        ->and($data->currency)->toBe('EUR')
        ->and($data->reference)->toBe(SettlementInstructions::orderReference($order))
        ->and($data->instructions)->toBe('Kasse im Foyer, ab 16 Uhr.')
        ->and(app(SettlementInstructions::class)->bankTransferFor($order))->toBeNull();
});

it('offers the brand\'s live account for repaying a reversal, and nothing without one', function (): void {
    $this->withBrand();
    $order = instructionsOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    $instructions = app(SettlementInstructions::class);

    expect($instructions->bankTransferForRepayment($order, '119.00'))->toBeNull();

    $account = SettlementAccount::factory()->bankTransfer()->create();
    $data = $instructions->bankTransferForRepayment($order, '59.50');

    expect($data->iban)->toBe('DE89370400440532013000')
        ->and($data->amount)->toBe('59.50')
        ->and($data->dueOn)->toBeNull();

    $account->forceFill(['disconnected_at' => now()])->save();

    expect($instructions->bankTransferForRepayment($order, '59.50'))->toBeNull();
});

it('builds a GiroCode payload for a euro amount and none for another currency', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $euro = instructionsOrder();
    deferredPendingPayment($euro, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);
    $franc = instructionsOrder(currency: 'CHF');
    deferredPendingPayment($franc, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);
    $instructions = app(SettlementInstructions::class);

    expect($instructions->giroCodeFor($instructions->bankTransferFor($euro))?->toString())
        ->toContain("\nEUR119.00\n")
        ->and($instructions->giroCodeFor($instructions->bankTransferFor($franc)))->toBeNull();
});

it('reads a payment\'s settlement row only inside the payment\'s own brand', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->onSite('Kasse im Foyer.')->create();
    $order = instructionsOrder();
    $payment = deferredPendingPayment($order, SettlementAccount::PROVIDER_ON_SITE, $account);
    $foreign = SettlementAccount::factory()->onSite('Fremde Kasse.')->create(['brand_id' => Brand::factory()->create()->id]);

    expect(app(SettlementInstructions::class)->accountOf($payment)?->is($account))->toBeTrue();

    $payment->forceFill(['settlement_account_id' => $foreign->id])->save();

    expect(app(SettlementInstructions::class)->accountOf($payment->fresh()))->toBeNull()
        ->and(app(SettlementInstructions::class)->onSiteFor($order)->instructions)->toBeNull();
});

it('never names a paid or cancelled invoice: a repayment by transfer uses the order reference and the payment\'s account', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = instructionsOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    $oldPayee = PayeeAccountData::ofBankTransferDetails(BankTransferDetailsData::ofDetails(
        array_merge($account->details, ['iban' => 'GB82WEST12345698765432']),
    ));
    Invoice::factory()->forOrder($order)->create(['paid_at' => now()->subDays(3), 'payee_account' => $oldPayee]);
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);
    $instructions = app(SettlementInstructions::class);

    $data = $instructions->bankTransferFor($order->fresh());

    expect($instructions->openInvoiceOf($order))->toBeNull()
        ->and($data->purpose)->toBe(SettlementInstructions::orderReference($order))
        ->and($data->purposeIsInvoiceNumber)->toBeFalse()
        ->and($data->iban)->toBe('DE89370400440532013000')
        ->and($instructions->giroCodeFor($data)?->toString())->toContain(SettlementInstructions::orderReference($order));

    $cancelledOrder = instructionsOrder();
    deferredPendingPayment($cancelledOrder, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);
    $stornoed = Invoice::factory()->forOrder($cancelledOrder)->create(['payee_account' => $oldPayee]);

    expect($instructions->openInvoiceOf($cancelledOrder)?->is($stornoed))->toBeTrue();

    CreditNote::factory()->create([
        'order_id' => $cancelledOrder->id,
        'invoice_id' => $stornoed->id,
        'reason_code' => IssueCreditNote::REASON_CANCELLATION,
        'billing_party' => $stornoed->billing_party,
        'seller' => $stornoed->seller,
    ]);

    expect($instructions->openInvoiceOf($cancelledOrder))->toBeNull()
        ->and($instructions->bankTransferFor($cancelledOrder)->purpose)->toBe(SettlementInstructions::orderReference($cancelledOrder));
});
