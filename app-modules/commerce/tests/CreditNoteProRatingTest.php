<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Data\CreditNoteLineSelectionData;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Commerce\Exceptions\CreditNoteExceedsInvoiceException;
use Konventix\Commerce\Listeners\RefundUnitsOnRegistrationQuantityReduced;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Registration\Events\RegistrationQuantityReduced;

/**
 * Spec §7: crediting k of n units of a discounted line credits
 * line_net × k ÷ n, and the credit that reaches the last uncredited unit
 * takes exactly the rest — so the credits of a line sum to what was charged
 * for it, to the cent, however the units are split. A refund pays back what
 * was paid.
 *
 * Helper names prefixed `creditProRating*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
final class CreditProRatingSpyAdapter implements SettlementAdapter
{
    /** @var list<array{amount: string}> */
    public array $refunds = [];

    public function markOrderPaid(string $accountId, Order $order, string $amountPaid, string $currency, string $settlementMethod): Order
    {
        return $order;
    }

    public function refund(string $accountId, Order $order, string $amount, string $currency): ?string
    {
        $this->refunds[] = ['amount' => $amount];

        return null;
    }
}

/**
 * One paid line, 3 × 10.00 net at 19 %, with a 1.00 net coupon allowance —
 * 29.00 net, 5.51 VAT, 34.51 gross, invoiced. 29.00 does not divide by three.
 *
 * @return array{0: Order, 1: OrderLine}
 */
function creditProRatingOrder(string $unit = '10.00', int $quantity = 3, string $discount = '1.00', ?string $registrationId = null): array
{
    $listNet = bcmul($unit, (string) $quantity, 2);
    $net = bcsub($listNet, $discount, 2);
    $tax = bcround(bcdiv(bcmul($net, '19', 4), '100', 4), 2);
    $gross = bcadd($net, $tax, 2);

    $order = Order::factory()->paid()->create([
        'settles_type' => $registrationId === null ? 'cart' : 'registration',
        'settles_id' => $registrationId ?? (string) Str::ulid(),
        'request_key' => $registrationId ?? (string) Str::ulid(),
        'currency' => 'EUR',
        'total_net' => $net,
        'total_tax' => $tax,
        'total_gross' => $gross,
    ]);

    $line = OrderLine::factory()->forOrder($order)->create([
        'label' => 'Weekend Ticket',
        'settles_kind' => 'registration',
        'settles_ref' => $registrationId ?? (string) Str::ulid(),
        'quantity' => $quantity,
        'unit_amount_net' => $unit,
        'tax_class' => TaxClass::Standard,
        'tax_rate' => '19.00',
        'discount_net' => $discount,
        'line_net' => $net,
        'line_tax' => $tax,
        'line_gross' => $gross,
    ]);

    Invoice::factory()->create([
        'order_id' => $order->getKey(),
        'total_net' => $net,
        'total_tax' => $tax,
        'total_gross' => $gross,
    ]);

    return [$order, $line];
}

it('credits a discounted line so the credits sum to line_net to the cent, however the units are split', function (array $splits, array $nets): void {
    $this->withBrand();
    Queue::fake();
    [$order, $line] = creditProRatingOrder();

    $rows = [];

    foreach ($splits as $units) {
        $note = app(IssueCreditNote::class)->handle(
            order: $order->refresh(),
            reasonCode: IssueCreditNote::REASON_REFUND,
            lines: [new CreditNoteLineSelectionData($line->getKey(), $units)],
        );

        $rows[] = CreditNoteLine::query()->where('credit_note_id', $note->getKey())->sole();
    }

    // In issue order — read per note, not by timestamp or key.
    $credited = collect($rows);

    expect($credited->map(fn (CreditNoteLine $row): string => (string) $row->line_net)->all())->toBe($nets);

    $sum = static fn (string $column): string => array_reduce(
        $credited->map(fn (CreditNoteLine $row): string => (string) $row->{$column})->all(),
        static fn (string $carry, string $amount): string => bcadd($carry, $amount, 2),
        '0.00',
    );

    // Net, VAT and gross each come back to exactly what the line charged,
    // and the allowance shares to exactly the line's allowance.
    expect($sum('line_net'))->toBe('29.00')
        ->and($sum('line_tax'))->toBe('5.51')
        ->and($sum('line_gross'))->toBe('34.51')
        ->and($sum('discount_net'))->toBe('1.00');

    // Every credited line still states the list price per unit (BT-146).
    expect($credited->map(fn (CreditNoteLine $row): string => (string) $row->unit_amount_net)->unique()->values()->all())->toBe(['10.00']);
})->with([
    'one by one' => [[1, 1, 1], ['9.67', '9.66', '9.67']],
    'two, then the last' => [[2, 1], ['19.33', '9.67']],
    'one, then the rest' => [[1, 2], ['9.67', '19.33']],
    'all at once' => [[3], ['29.00']],
]);

it('writes the credited units\' share of the allowance onto the credit note line', function (): void {
    $this->withBrand();
    Queue::fake();
    [$order, $line] = creditProRatingOrder();

    $note = app(IssueCreditNote::class)->handle(
        order: $order,
        reasonCode: IssueCreditNote::REASON_REFUND,
        lines: [new CreditNoteLineSelectionData($line->getKey(), 1)],
    );

    $row = CreditNoteLine::query()->where('credit_note_id', $note->getKey())->sole();

    // 10.00 list for the unit, 9.67 credited: 0.33 of the allowance.
    expect((string) $row->discount_net)->toBe('0.33')
        ->and((string) $row->line_net)->toBe('9.67')
        ->and((string) $row->line_tax)->toBe('1.84')
        ->and((string) $note->total_gross)->toBe('11.51');
});

it('still refuses a unit more than the line has, discount or not', function (): void {
    $this->withBrand();
    Queue::fake();
    [$order, $line] = creditProRatingOrder();

    app(IssueCreditNote::class)->handle(order: $order, reasonCode: IssueCreditNote::REASON_REFUND, lines: [new CreditNoteLineSelectionData($line->getKey(), 3)]);

    expect(fn () => app(IssueCreditNote::class)->handle(
        order: $order->refresh(),
        reasonCode: IssueCreditNote::REASON_REFUND,
        lines: [new CreditNoteLineSelectionData($line->getKey(), 1)],
    ))->toThrow(CreditNoteExceedsInvoiceException::class);
});

it('credits an undiscounted line exactly as before', function (): void {
    $this->withBrand();
    Queue::fake();
    [$order, $line] = creditProRatingOrder(unit: '19.00', discount: '0.00');

    $note = app(IssueCreditNote::class)->handle(
        order: $order,
        reasonCode: IssueCreditNote::REASON_REFUND,
        lines: [new CreditNoteLineSelectionData($line->getKey(), 1)],
    );

    expect((string) $note->total_net)->toBe('19.00')
        ->and((string) $note->total_tax)->toBe('3.61')
        ->and((string) CreditNoteLine::query()->sole()->discount_net)->toBe('0.00');
});

it('refunds a quantity reduction on a discounted line at the pro-rated price the buyer paid', function (): void {
    $brand = $this->withBrand();
    Queue::fake();
    $registrationId = (string) Str::ulid();
    // 3 × 19.00 net, 3.00 net off: 54.00 net, 10.26 VAT, 64.26 gross.
    [$order, $line] = creditProRatingOrder(unit: '19.00', discount: '3.00', registrationId: $registrationId);

    $account = SettlementAccount::factory()->create(['provider' => 'credit-spy']);
    Payment::factory()->create([
        'order_id' => $order->getKey(),
        'settlement_account_id' => $account->getKey(),
        'provider' => 'credit-spy',
        'status' => PaymentStatus::Succeeded,
        'amount' => $order->total_gross,
        'currency' => 'EUR',
        'received_at' => now(),
    ]);
    app(SettlementAdapterRegistry::class)->register('credit-spy', CreditProRatingSpyAdapter::class);
    $spy = new CreditProRatingSpyAdapter;
    app()->instance(CreditProRatingSpyAdapter::class, $spy);

    app(RefundUnitsOnRegistrationQuantityReduced::class)->handle(new RegistrationQuantityReduced(
        registrationId: $registrationId,
        reductionId: (string) Str::ulid(),
        registrationTypeId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        registrantUserId: (string) Str::ulid(),
        removedUnits: 1,
        previousQuantity: 3,
        newQuantity: 2,
        removedGrants: [[
            'kind' => 'admission',
            'role' => 'visitor',
            'quantity' => 1,
            'resource_type_id' => null,
            'resource_type_ids' => null,
            'seating_mode' => null,
        ]],
        reasonCode: 'registrant-request',
        reducedByUserId: null,
        reducedAt: now()->toIso8601String(),
    ));

    // 54.00 × 1 ÷ 3 = 18.00 net, 3.42 VAT — not the 19.00 list price.
    expect($spy->refunds)->toHaveCount(1)
        ->and($spy->refunds[0]['amount'])->toBe('21.42');

    $row = CreditNoteLine::query()->sole();

    expect((string) $row->line_net)->toBe('18.00')
        ->and((string) $row->discount_net)->toBe('1.00');
});

it('never credits a negative partial on a tiny discounted line (cumulative rounding)', function (): void {
    $this->withBrand();
    Queue::fake();
    // 7 × 0.10 list = 0.70 net, 0.65 allowance: 0.05 net charged for seven units.
    [$order, $line] = creditProRatingOrder('0.10', 7, '0.65');

    $nets = [];
    $discounts = [];
    $taxes = [];

    foreach (range(1, 7) as $ignored) {
        $note = app(IssueCreditNote::class)->handle(
            order: $order->refresh(),
            reasonCode: IssueCreditNote::REASON_REFUND,
            lines: [new CreditNoteLineSelectionData($line->getKey(), 1)],
        );

        $row = CreditNoteLine::query()->where('credit_note_id', $note->getKey())->sole();
        $nets[] = (string) $row->line_net;
        $taxes[] = (string) $row->line_tax;
        $discounts[] = (string) $row->discount_net;
    }

    foreach ([$nets, $taxes, $discounts] as $column) {
        foreach ($column as $amount) {
            expect(bccomp($amount, '0.00', 2))->toBeGreaterThanOrEqual(0);
        }
    }

    $sum = static fn (array $amounts): string => array_reduce($amounts, static fn (string $carry, string $amount): string => bcadd($carry, $amount, 2), '0.00');

    expect($sum($nets))->toBe('0.05')
        ->and($sum($discounts))->toBe('0.65')
        ->and($sum($taxes))->toBe((string) $line->line_tax);
});

it('credits an undiscounted line at unit times units through the calculator, with no allowance appearing', function (): void {
    $this->withBrand();
    Queue::fake();
    // 4 × 3.33 undiscounted, but the stored line_net carries a stray cent (13.34, as a
    // line priced from a 4-decimal source would): pro-rating it would invent a negative
    // allowance. The undiscounted rule is unit × units, as before coupons.
    [$order, $line] = creditProRatingOrder('3.33', 4, '0.00');
    $line->forceFill(['line_net' => '13.34', 'line_tax' => '2.53', 'line_gross' => '15.87'])->save();

    $note = app(IssueCreditNote::class)->handle(
        order: $order->refresh(),
        reasonCode: IssueCreditNote::REASON_REFUND,
        lines: [new CreditNoteLineSelectionData($line->getKey(), 1)],
    );

    $row = CreditNoteLine::query()->where('credit_note_id', $note->getKey())->sole();

    // 3.33 net, 0.63 VAT (3.33 × 19 % = 0.6327), no allowance.
    expect((string) $row->line_net)->toBe('3.33')
        ->and((string) $row->line_tax)->toBe('0.63')
        ->and((string) $row->discount_net)->toBe('0.00');
});
