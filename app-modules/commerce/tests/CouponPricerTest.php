<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Konventix\Commerce\Coupons\CouponPricer;
use Konventix\Commerce\Coupons\CouponPricing;
use Konventix\Commerce\Coupons\CouponSubject;
use Konventix\Commerce\Coupons\PricedLine;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Commerce\Enums\TaxTreatment;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Tax\TaxCalculator;

/**
 * ADR-0079 / spec §5 and §12: the pure pricer and the calculator's line
 * allowance, against hand-computed figures. Every expected amount carries
 * its arithmetic: bcmath at scale 4 (truncating), half-up to cents per
 * coupon and line, tax per line on the discounted net.
 *
 * Coupons are unsaved models with a fixed id and their `targets` relation
 * set — the pricer reads nothing else and touches no database.
 *
 * Helper names prefixed `couponPricer*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function couponPricerLine(
    string $key,
    int $position,
    string $unitNet,
    int $quantity = 1,
    string $rate = '19.00',
    string $display = 'gross',
    ?CouponSubject $subject = null,
): PricedLine {
    return new PricedLine(
        key: $key,
        position: $position,
        unitAmountNet: $unitNet,
        quantity: $quantity,
        taxRate: $rate,
        display: $display,
        subject: $subject ?? new CouponSubject(eventId: null, registrationTypeId: null, productId: null, variantId: null),
    );
}

/**
 * @param  list<array{0: CouponTargetKind, 1: string}>  $targets
 */
function couponPricerCoupon(string $id, CouponKind $kind, string $value, ?int $maxUnits = null, array $targets = []): Coupon
{
    $coupon = (new Coupon)->forceFill([
        'id' => $id,
        'kind' => $kind,
        'value' => $value,
        'max_units_per_order' => $maxUnits,
    ]);

    $coupon->setRelation('targets', new Collection(array_map(
        static fn (array $target): CouponTarget => (new CouponTarget)->forceFill([
            'coupon_id' => $id,
            'kind' => $target[0],
            'target_id' => $target[1],
        ]),
        $targets,
    )));

    return $coupon;
}

/**
 * @return array<string, string> "coupon@line" => discount net, in the pricer's own order
 */
function couponPricerAllocations(CouponPricing $pricing): array
{
    $map = [];

    foreach ($pricing->allocations as $allocation) {
        $map[$allocation->couponId.'@'.$allocation->lineKey] = $allocation->discountNet;
    }

    return $map;
}

/** The line's gross after its discount, through the calculator's one rounding point. */
function couponPricerGross(PricedLine $line, CouponPricing $pricing): string
{
    return (new TaxCalculator)->lineAtRate('line', $line->quantity, $line->unitAmountNet, TaxClass::Standard, $line->taxRate, $pricing->discountNetFor($line->key))->lineGross;
}

// --- The calculator's line allowance ----------------------------------------

it('takes the discount off the rounded line net and taxes what is left', function (): void {
    // 2 × 50.00 = 100.00 list net − 28.00 = 72.00; 72.00 × 19 % = 13.68; 85.68 gross.
    $line = (new TaxCalculator)->lineAtRate('Ticket', 2, '50.00', TaxClass::Standard, '19.00', '28.00');

    expect($line->unitAmountNet)->toBe('50.00')
        ->and($line->discountNet)->toBe('28.00')
        ->and($line->lineNet)->toBe('72.00')
        ->and($line->lineTax)->toBe('13.68')
        ->and($line->lineGross)->toBe('85.68');
});

it('floors a line at zero and records only the discount it could use', function (): void {
    $line = (new TaxCalculator)->lineAtRate('Ticket', 1, '10.00', TaxClass::Standard, '19.00', '12.00');

    expect($line->discountNet)->toBe('10.00')
        ->and($line->lineNet)->toBe('0.00')
        ->and($line->lineTax)->toBe('0.00')
        ->and($line->lineGross)->toBe('0.00');
});

it('reads a missing discount_net as none', function (): void {
    $result = (new TaxCalculator)->calculate([
        ['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '30.00', 'tax_class' => 'standard'],
        ['label' => 'Shirt', 'quantity' => 1, 'unit_amount_net' => '30.00', 'tax_class' => 'standard', 'discount_net' => '10.00'],
    ], false, null, 'DE');

    // 30.00 → 35.70; 30.00 − 10.00 = 20.00 → 20.00 + 3.80 = 23.80; total 59.50.
    expect($result->lines[0]->discountNet)->toBe('0.00')
        ->and($result->lines[0]->lineGross)->toBe('35.70')
        ->and($result->lines[1]->discountNet)->toBe('10.00')
        ->and($result->lines[1]->lineGross)->toBe('23.80')
        ->and($result->totalNet)->toBe('50.00')
        ->and($result->totalGross)->toBe('59.50');
});

// --- Rule 1: order of application -------------------------------------------

it('applies target price, then percent, then amounts, whatever order the codes came in', function (): void {
    // One 19 % gross line: 100.00 net = 119.00 gross. Applied: €10 per
    // order, 10 %, target €59.50 — run as target → percent → per order.
    //   target  59.50 × 100 / 119 = 50.0000 net; 100 − 50 = 50.00 off
    //   10 %    of the 50.0000 left = 5.0000 → 5.00 off
    //   €10     10.00 × 100 / 119 = 8.4033 net → 8.40 off
    // net 100 − 63.40 = 36.60; tax 6.954 → 6.95; gross 43.55
    // (the buyer's view: 119.00 → 59.50 → 53.55 → 43.55).
    $line = couponPricerLine('ticket', 1, '100.00');

    $pricing = (new CouponPricer)->price([$line], [
        couponPricerCoupon('per-order', CouponKind::AmountPerOrder, '10.00'),
        couponPricerCoupon('percent', CouponKind::Percent, '10.00'),
        couponPricerCoupon('target', CouponKind::TargetPrice, '59.50'),
    ]);

    expect(couponPricerAllocations($pricing))->toBe([
        'target@ticket' => '50.00',
        'percent@ticket' => '5.00',
        'per-order@ticket' => '8.40',
    ])
        ->and($pricing->discountNetFor('ticket'))->toBe('63.40')
        ->and($pricing->discountNetForCoupon('per-order'))->toBe('8.40')
        ->and(couponPricerGross($line, $pricing))->toBe('43.55');
});

it('keeps the applied order within one kind', function (): void {
    // 10.00 net = 11.90 gross; two €8 per-unit codes.
    //   first   8.00 × 100 / 119 = 6.7226 → 6.72 off
    //   second  min(6.7226, the 3.2774 left) = 3.2774 → 3.28 off
    // 6.72 + 3.28 = 10.00: the line is free, the second code's rest is lost.
    $line = couponPricerLine('shirt', 1, '10.00');

    $pricing = (new CouponPricer)->price([$line], [
        couponPricerCoupon('first', CouponKind::AmountPerUnit, '8.00'),
        couponPricerCoupon('second', CouponKind::AmountPerUnit, '8.00'),
    ]);

    expect(couponPricerAllocations($pricing))->toBe(['first@shirt' => '6.72', 'second@shirt' => '3.28'])
        ->and(couponPricerGross($line, $pricing))->toBe('0.00');
});

// --- Rule 3: percent compounds ----------------------------------------------

it('compounds two percentages: 20 % then 10 % is 28 %', function (): void {
    // 2 × 50.00 net. 20 %: 10.0000 per unit → 40.0000; 10 %: 4.0000 per unit → 36.0000.
    // 20.00 + 8.00 = 28.00 = 28 % of 100.00; net 72.00, tax 13.68, gross 85.68.
    $line = couponPricerLine('ticket', 1, '50.00', quantity: 2);

    $pricing = (new CouponPricer)->price([$line], [
        couponPricerCoupon('twenty', CouponKind::Percent, '20.00'),
        couponPricerCoupon('ten', CouponKind::Percent, '10.00'),
    ]);

    expect(couponPricerAllocations($pricing))->toBe(['twenty@ticket' => '20.00', 'ten@ticket' => '8.00'])
        ->and(couponPricerGross($line, $pricing))->toBe('85.68');
});

// --- Rule 4: amount per order across rates ----------------------------------

it('splits an order amount across a 19 % and a 7 % line by what each still costs', function (): void {
    // €10 gross over 119.00 (100.00 net at 19 %) and 53.50 (50.00 net at 7 %); total 172.50.
    //   1000 ct × 119 / 172.5  = 689.8550 → 689, remainder .8550
    //   1000 ct × 53.5 / 172.5 = 310.1449 → 310, remainder .1449
    //   one cent left → the larger remainder: 690 ct and 310 ct
    //   6.90 × 100 / 119 = 5.7983 → 5.80 net;  3.10 × 100 / 107 = 2.8971 → 2.90 net
    // standard: 94.20 + 17.898→17.90 = 112.10 (119.00 − 6.90)
    // reduced:  47.10 + 3.297→3.30   = 50.40  (53.50 − 3.10); total 162.50 = 172.50 − 10.00
    $standard = couponPricerLine('standard', 1, '100.00');
    $reduced = couponPricerLine('reduced', 2, '50.00', rate: '7.00');

    $pricing = (new CouponPricer)->price([$standard, $reduced], [
        couponPricerCoupon('ten-off', CouponKind::AmountPerOrder, '10.00'),
    ]);

    $result = (new TaxCalculator)->calculate([
        ['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '100.00', 'tax_class' => 'standard', 'discount_net' => $pricing->discountNetFor('standard')],
        ['label' => 'Book', 'quantity' => 1, 'unit_amount_net' => '50.00', 'tax_class' => 'reduced', 'discount_net' => $pricing->discountNetFor('reduced')],
    ], false, null, 'DE');

    expect(couponPricerAllocations($pricing))->toBe(['ten-off@standard' => '5.80', 'ten-off@reduced' => '2.90'])
        ->and($result->lines[0]->lineGross)->toBe('112.10')
        ->and($result->lines[1]->lineGross)->toBe('50.40')
        ->and($result->totalGross)->toBe('162.50');
});

it('gives the last cent of an even split to the lower position', function (): void {
    // €1.00 over three net-displayed 10.00 lines: 100 ct × 10 / 30 = 33.3333 each
    // → 33 + 33 + 33, one cent left; remainders and amounts tie, so position 1 takes it.
    $lines = [
        couponPricerLine('a', 1, '10.00', display: 'net'),
        couponPricerLine('b', 2, '10.00', display: 'net'),
        couponPricerLine('c', 3, '10.00', display: 'net'),
    ];

    $pricing = (new CouponPricer)->price($lines, [couponPricerCoupon('euro', CouponKind::AmountPerOrder, '1.00')]);

    expect(couponPricerAllocations($pricing))->toBe(['euro@a' => '0.34', 'euro@b' => '0.33', 'euro@c' => '0.33']);
});

it('hands the rounding excess back over coupons that still have something, never below zero', function (): void {
    // One net-displayed unit of 0.0125: list net rounds to 0.01. 40 % takes 0.0050 → 0.01;
    // 75 % of the 0.0075 left takes 0.0056 → 0.01; 10 % of the 0.0019 left takes 0.0001
    // → 0.00. Rounded 0.01 + 0.01 + 0.00 = 0.02, one cent over the line. The last
    // coupon has nothing to give back (it used to go to -0.01 and the others kept
    // their cents), so the cent comes off the one before it.
    $line = couponPricerLine('tiny', 1, '0.0125', display: 'net');

    $pricing = (new CouponPricer)->price([$line], [
        couponPricerCoupon('a', CouponKind::Percent, '40.00'),
        couponPricerCoupon('b', CouponKind::Percent, '75.00'),
        couponPricerCoupon('c', CouponKind::Percent, '10.00'),
    ]);

    expect(couponPricerAllocations($pricing))->toBe(['a@tiny' => '0.01'])
        ->and($pricing->discountNetFor('tiny'))->toBe('0.01');
});

// --- Rule 5: floor at zero --------------------------------------------------

it('floors a line at zero and loses the rest', function (CouponKind $kind, string $value): void {
    // 10.00 net = 11.90 gross; €20 per unit (20 × 100 / 119 = 16.8067 > 10) or
    // €50 per order (50 ≥ 11.90): either way exactly the 10.00 the line costs.
    $line = couponPricerLine('shirt', 1, '10.00');

    $pricing = (new CouponPricer)->price([$line], [couponPricerCoupon('big', $kind, $value)]);

    expect(couponPricerAllocations($pricing))->toBe(['big@shirt' => '10.00'])
        ->and(couponPricerGross($line, $pricing))->toBe('0.00');
})->with([
    'per unit' => [CouponKind::AmountPerUnit, '20.00'],
    'per order' => [CouponKind::AmountPerOrder, '50.00'],
]);

it('never raises a price to a target above it', function (): void {
    // 40.00 net = 47.60 gross, target 59.50 gross: nothing to take off.
    $pricing = (new CouponPricer)->price([couponPricerLine('ticket', 1, '40.00')], [
        couponPricerCoupon('target', CouponKind::TargetPrice, '59.50'),
    ]);

    expect($pricing->isEmpty())->toBeTrue()
        ->and($pricing->discountNetFor('ticket'))->toBe('0.00');
});

// --- Rule 6: unit cap, most expensive first ---------------------------------

it('caps the discounted units, most expensive first, then by position', function (int $cap, array $expected): void {
    // cheap: 2 × 20.00 net (23.80 gross each), position 1
    // dear1, dear2: 1 × 50.00 net (59.50 gross) each, positions 2 and 3
    // 50 % off per unit: dear 25.00, cheap 10.00. Units by price: dear1, dear2, cheap, cheap.
    $lines = [
        couponPricerLine('cheap', 1, '20.00', quantity: 2),
        couponPricerLine('dear1', 2, '50.00'),
        couponPricerLine('dear2', 3, '50.00'),
    ];

    $pricing = (new CouponPricer)->price($lines, [couponPricerCoupon('half', CouponKind::Percent, '50.00', maxUnits: $cap)]);

    expect(couponPricerAllocations($pricing))->toBe($expected);
})->with([
    'one unit: the tie between the two dear lines goes to the lower position' => [1, ['half@dear1' => '25.00']],
    'three units: both dear ones, then one of the two cheap units' => [3, ['half@cheap' => '10.00', 'half@dear1' => '25.00', 'half@dear2' => '25.00']],
]);

// --- Rule 8: basis follows the line's display --------------------------------

it('reads an amount as gross on a gross line and as net on a net line', function (string $display, string $discount, string $gross): void {
    // gross: €5 = 5 × 100 / 119 = 4.2016 → 4.20 net; 95.80 + 18.202→18.20 = 114.00 (119.00 − 5.00)
    // net:   €5 = 5.00 net;                         95.00 + 18.05         = 113.05
    $line = couponPricerLine('ticket', 1, '100.00', display: $display);

    $pricing = (new CouponPricer)->price([$line], [couponPricerCoupon('five', CouponKind::AmountPerUnit, '5.00')]);

    expect($pricing->discountNetFor('ticket'))->toBe($discount)
        ->and(couponPricerGross($line, $pricing))->toBe($gross);
})->with([
    'gross line' => ['gross', '4.20', '114.00'],
    'net line' => ['net', '5.00', '113.05'],
]);

it('reads a target price as net on a net line', function (): void {
    // 2 × 100.00 net, target 50.00 net each → 2 × 50.00 = 100.00 off; 100.00 + 19.00 = 119.00.
    $line = couponPricerLine('ticket', 1, '100.00', quantity: 2, display: 'net');

    $pricing = (new CouponPricer)->price([$line], [couponPricerCoupon('target', CouponKind::TargetPrice, '50.00')]);

    expect($pricing->discountNetFor('ticket'))->toBe('100.00')
        ->and(couponPricerGross($line, $pricing))->toBe('119.00');
});

// --- Rule 9: §19 and reverse charge need no special case ---------------------

it('takes the whole amount off under §19, where gross is net', function (): void {
    // The rate a §19 seller resolves is 0: €5 gross = 5 × 100 / 100 = 5.00 net; 95.00, no tax.
    $pricing = (new CouponPricer)->price([couponPricerLine('ticket', 1, '100.00', rate: '0.00')], [
        couponPricerCoupon('five', CouponKind::AmountPerUnit, '5.00'),
    ]);

    $result = (new TaxCalculator)->calculate([
        ['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '100.00', 'tax_class' => 'standard', 'discount_net' => $pricing->discountNetFor('ticket')],
    ], true, null, 'DE');

    expect($pricing->discountNetFor('ticket'))->toBe('5.00')
        ->and($result->treatment)->toBe(TaxTreatment::SmallBusiness)
        ->and($result->totalTax)->toBe('0.00')
        ->and($result->totalGross)->toBe('95.00');
});

it('discounts a reverse-charge line on its net', function (): void {
    // B2B, VAT id in Austria: rate 0. 10 % of 250.00 = 25.00; 225.00, no tax.
    $pricing = (new CouponPricer)->price([couponPricerLine('booth', 1, '250.00', rate: '0.00', display: 'net')], [
        couponPricerCoupon('ten', CouponKind::Percent, '10.00'),
    ]);

    $result = (new TaxCalculator)->calculate([
        ['label' => 'Booth', 'quantity' => 1, 'unit_amount_net' => '250.00', 'tax_class' => 'standard', 'discount_net' => $pricing->discountNetFor('booth')],
    ], false, 'ATU12345678', 'AT');

    expect($pricing->discountNetFor('booth'))->toBe('25.00')
        ->and($result->treatment)->toBe(TaxTreatment::ReverseCharge)
        ->and($result->totalGross)->toBe('225.00');
});

// --- Targets ------------------------------------------------------------------

it('discounts only the lines a coupon targets', function (): void {
    // 10 % on the shirt only: 10 % of 20.00 = 2.00; the ticket keeps its price.
    $ticket = couponPricerLine('ticket', 1, '100.00', subject: new CouponSubject('event-1', 'type-1', null, null));
    $shirt = couponPricerLine('shirt', 2, '20.00', subject: new CouponSubject('event-1', null, 'product-shirt', 'variant-m'));

    $pricing = (new CouponPricer)->price([$ticket, $shirt], [
        couponPricerCoupon('merch', CouponKind::Percent, '10.00', targets: [[CouponTargetKind::Product, 'product-shirt']]),
    ]);

    expect(couponPricerAllocations($pricing))->toBe(['merch@shirt' => '2.00'])
        ->and($pricing->discountNetFor('ticket'))->toBe('0.00');
});

it('matches a subject against a coupon\'s targets', function (array $targets, bool $matches): void {
    $subject = new CouponSubject(eventId: 'event-1', registrationTypeId: 'type-1', productId: null, variantId: null);

    expect((new CouponPricer)->matches(couponPricerCoupon('c', CouponKind::Percent, '10.00', targets: $targets), $subject))->toBe($matches);
})->with([
    'no targets: everything' => [[], true],
    'its event' => [[[CouponTargetKind::Event, 'event-1']], true],
    'another event' => [[[CouponTargetKind::Event, 'event-2']], false],
    'its registration type' => [[[CouponTargetKind::RegistrationType, 'type-1']], true],
    'a product, on a registration line' => [[[CouponTargetKind::Product, 'product-1']], false],
    'any one of several' => [[[CouponTargetKind::Event, 'event-2'], [CouponTargetKind::RegistrationType, 'type-1']], true],
]);

it('matches product and variant targets on a product line', function (): void {
    $subject = new CouponSubject(eventId: null, registrationTypeId: null, productId: 'product-1', variantId: 'variant-1');
    $pricer = new CouponPricer;

    expect($pricer->matches(couponPricerCoupon('p', CouponKind::Percent, '10.00', targets: [[CouponTargetKind::Product, 'product-1']]), $subject))->toBeTrue()
        ->and($pricer->matches(couponPricerCoupon('v', CouponKind::Percent, '10.00', targets: [[CouponTargetKind::ProductVariant, 'variant-1']]), $subject))->toBeTrue()
        ->and($pricer->matches(couponPricerCoupon('w', CouponKind::Percent, '10.00', targets: [[CouponTargetKind::ProductVariant, 'variant-2']]), $subject))->toBeFalse()
        ->and($pricer->matches(couponPricerCoupon('e', CouponKind::Percent, '10.00', targets: [[CouponTargetKind::Event, 'event-1']]), $subject))->toBeFalse();
});

it('refuses a coupon whose targets were not loaded', function (): void {
    $coupon = (new Coupon)->forceFill(['id' => 'unloaded', 'kind' => CouponKind::Percent, 'value' => '10.00', 'max_units_per_order' => null]);

    expect(fn () => (new CouponPricer)->matches($coupon, new CouponSubject(null, null, null, null)))
        ->toThrow(LogicException::class);
});

// --- #443: paths the first round left untested -------------------------------

it('gives a tied rounding cent to the line with the higher amount before the lower position', function (): void {
    // €0.02 over net-displayed 10.00 (position 1) and 30.00 (position 2): 2 ct × 10 / 40 = 0.5 and
    // 2 ct × 30 / 40 = 1.5 — floors 0 and 1, remainders .5 and .5, one cent left. A tie on the
    // remainder goes to the higher line amount (rule 4), not the lower position: 0.00 and 0.02.
    $lines = [
        couponPricerLine('small', 1, '10.00', display: 'net'),
        couponPricerLine('large', 2, '30.00', display: 'net'),
    ];

    $pricing = (new CouponPricer)->price($lines, [couponPricerCoupon('cents', CouponKind::AmountPerOrder, '0.02')]);

    expect(couponPricerAllocations($pricing))->toBe(['cents@large' => '0.02']);
});

it('splits an order amount unevenly by what each line still costs, to the cent', function (): void {
    // €10 over net-displayed 10.00 and 30.00 at one rate: 1000 ct × 10 / 40 = 250 and 750 exactly.
    $lines = [
        couponPricerLine('small', 1, '10.00', display: 'net'),
        couponPricerLine('large', 2, '30.00', display: 'net'),
    ];

    $pricing = (new CouponPricer)->price($lines, [couponPricerCoupon('ten', CouponKind::AmountPerOrder, '10.00')]);

    expect(couponPricerAllocations($pricing))->toBe(['ten@small' => '2.50', 'ten@large' => '7.50']);
});

it('caps an amount per unit at the units with the highest list price', function (int $cap, array $expected): void {
    // cheap: 2 × 20.00 net (position 1); dear1, dear2: 1 × 50.00 net (positions 2, 3).
    // €10 gross per unit = 10 × 100 / 119 = 8.4033 net a unit → 8.40 per discounted unit.
    $lines = [
        couponPricerLine('cheap', 1, '20.00', quantity: 2),
        couponPricerLine('dear1', 2, '50.00'),
        couponPricerLine('dear2', 3, '50.00'),
    ];

    $pricing = (new CouponPricer)->price($lines, [couponPricerCoupon('tenper', CouponKind::AmountPerUnit, '10.00', maxUnits: $cap)]);

    expect(couponPricerAllocations($pricing))->toBe($expected);
})->with([
    'one unit: the dear line with the lower position' => [1, ['tenper@dear1' => '8.40']],
    'three units: both dear ones, then one cheap unit' => [3, ['tenper@cheap' => '8.40', 'tenper@dear1' => '8.40', 'tenper@dear2' => '8.40']],
]);

it('caps a target price at the units with the highest list price', function (int $cap, array $expected): void {
    // Target €11.90 gross = 10.00 net a unit: a dear unit (50.00) loses 40.00, a cheap one (20.00) 10.00.
    $lines = [
        couponPricerLine('cheap', 1, '20.00', quantity: 2),
        couponPricerLine('dear1', 2, '50.00'),
        couponPricerLine('dear2', 3, '50.00'),
    ];

    $pricing = (new CouponPricer)->price($lines, [couponPricerCoupon('target', CouponKind::TargetPrice, '11.90', maxUnits: $cap)]);

    expect(couponPricerAllocations($pricing))->toBe($expected);
})->with([
    'two units: the dear ones only' => [2, ['target@dear1' => '40.00', 'target@dear2' => '40.00']],
    'three units: the dear ones, then one cheap unit' => [3, ['target@cheap' => '10.00', 'target@dear1' => '40.00', 'target@dear2' => '40.00']],
    'no cap: every unit' => [99, ['target@cheap' => '20.00', 'target@dear1' => '40.00', 'target@dear2' => '40.00']],
]);
