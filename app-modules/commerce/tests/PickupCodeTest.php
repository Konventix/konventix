<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Fulfillment\PickupCode;
use Konventix\Commerce\Fulfillment\PickupCodeImage;
use Konventix\Commerce\Fulfillment\PickupCodes;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * F5c (D-COM-22, ADR-0087 point 5): a paid pickup order has an opaque,
 * short, human-typable code, unique per brand, drawn when the order is paid
 * and never before, never for an order with nothing to collect — and a QR of
 * it the entrance app's prefix dispatch can recognise. Local helpers are
 * prefixed `pickupCodeCase*`.
 */
it('draws codes as XXXX-XXXX from the unambiguous alphabet', function (): void {
    $seen = [];

    for ($i = 0; $i < 500; $i++) {
        $code = PickupCode::generate();
        $seen[$code] = true;

        expect($code)->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/')
            ->and($code)->not->toMatch('/[01OIL]/')
            ->and(PickupCode::isCanonical($code))->toBeTrue();
    }

    // 31^8 codes: five hundred draws do not collide.
    expect($seen)->toHaveCount(500);
});

it('reads back whatever a person typed or a scanner read', function (): void {
    $code = 'K7QM-4XWD';

    expect(PickupCode::normalise('K7QM-4XWD'))->toBe($code)
        ->and(PickupCode::normalise('k7qm4xwd'))->toBe($code)
        ->and(PickupCode::normalise('  k7qm 4xwd '))->toBe($code)
        ->and(PickupCode::normalise('K7QM--4XWD'))->toBe($code)
        ->and(PickupCode::normalise(PickupCode::qrPayload($code)))->toBe($code)
        ->and(PickupCode::normalise('kvxp1.k7qm-4xwd'))->toBe($code)
        // Not a whole code, or a character outside the alphabet (0, O, 1, I, L).
        ->and(PickupCode::normalise('K7QM'))->toBeNull()
        ->and(PickupCode::normalise('K7QM-4XWDE'))->toBeNull()
        ->and(PickupCode::normalise('K7QM-4XW0'))->toBeNull()
        ->and(PickupCode::normalise('K7QM-4XWL'))->toBeNull()
        ->and(PickupCode::normalise(''))->toBeNull()
        ->and(PickupCode::fragment('kvxp1.k7q'))->toBe('K7Q');
});

it('reads a code pasted from a mail, a chat or a document, whatever the program made of its hyphen', function (string $pasted): void {
    expect(PickupCode::normalise($pasted))->toBe('K7QM-4XWD')
        ->and(PickupCode::fragment($pasted))->toStartWith('K7QM');
})->with([
    'en dash' => ["K7QM\u{2013}4XWD"],
    'em dash' => ["K7QM\u{2014}4XWD"],
    'non-breaking hyphen' => ["K7QM\u{2011}4XWD"],
    'figure dash' => ["K7QM\u{2012}4XWD"],
    'minus sign' => ["K7QM\u{2212}4XWD"],
    'soft hyphen' => ["K7QM\u{00AD}4XWD"],
    'non-breaking space around' => ["\u{00A0}K7QM-4XWD\u{00A0}"],
    'narrow no-break space instead of the hyphen' => ["K7QM\u{202F}4XWD"],
    'zero-width space and byte-order mark' => ["\u{FEFF}K7QM\u{200B}-4XWD"],
    'tabs and a line break' => ["\tK7QM-4XWD\r\n"],
    'lower case with an en dash' => ["k7qm\u{2013}4xwd"],
    'the QR payload with an en dash' => ["KVXP1.K7QM\u{2013}4XWD"],
    'the QR payload, lower case, with a space' => ['kvxp1.k7qm 4xwd'],
]);

it('does not read a pasted string that is not a code', function (string $pasted): void {
    expect(PickupCode::normalise($pasted))->toBeNull();
})->with([
    'a ticket reference with a zero' => ["K7QM\u{2013}4XW0"],
    'one character short' => ["K7QM\u{2013}4XW"],
    'a word' => ['Abholung'],
    'invalid UTF-8' => ["\xC3\x28"],
]);

it('puts a recognisable prefix and nothing else on the QR', function (): void {
    expect(PickupCode::qrPayload('K7QM-4XWD'))->toBe('KVXP1.K7QM-4XWD')
        ->and(PickupCode::QR_PREFIX)->toBe('KVXP1.')
        ->and(PickupCode::isScan('KVXP1.K7QM-4XWD'))->toBeTrue()
        ->and(PickupCode::isScan(' KVXP1.K7QM-4XWD '))->toBeTrue()
        // A ticket token is never mistaken for a pickup code, nor the reverse.
        ->and(PickupCode::isScan('KVX1.eyJhbGciOiJFZERTQSJ9'))->toBeFalse()
        ->and(PickupCode::isScan('K7QM-4XWD'))->toBeFalse();
});

it('renders the QR as an inline SVG for the page and a PNG for the mails, one per code', function (): void {
    $images = new PickupCodeImage;
    $svg = $images->svg('K7QM-4XWD');

    expect($svg)->toStartWith('<svg')
        ->and($svg)->not->toContain('<?xml')
        // Deterministic for a code, different for another.
        ->and($images->svg('K7QM-4XWD'))->toBe($svg)
        ->and($images->svg('K7QM-4XWE'))->not->toBe($svg)
        // The PNG for the mails: a real PNG, deterministic, different per code.
        ->and(substr($images->png('K7QM-4XWD'), 0, 8))->toBe("\x89PNG\r\n\x1a\n")
        ->and($images->png('K7QM-4XWD'))->toBe($images->png('K7QM-4XWD'))
        ->and($images->png('K7QM-4XWE'))->not->toBe($images->png('K7QM-4XWD'))
        ->and(strlen($images->png('K7QM-4XWD')))->toBeLessThan(10 * 1024)
        ->and(PickupCodeImage::ATTACHMENT)->toBe('pickup-code.png');
});

/** A pending pickup order of `$brand`, paid by a card payment through the webhook-side transition. */
function pickupCodeCaseCardPaid(Brand $brand, FulfillmentType $type = FulfillmentType::PickupAtEvent): Order
{
    $payer = User::factory()->create();
    $order = pickupCodeOrder($brand, $payer, type: $type);

    $payment = Payment::factory()->create([
        'order_id' => $order->getKey(),
        'provider' => 'stripe',
        'amount' => $order->total_gross,
        'currency' => $order->currency,
    ]);
    app(RecordPaymentSuccess::class)->handle($payment);

    return $order->fresh();
}

it('draws no code before the order is paid', function (): void {
    $brand = fulfillmentBrand();
    $order = pickupCodeOrder($brand, User::factory()->create());

    expect($order->status)->toBe(OrderStatus::Pending)
        ->and($order->fulfillment_type)->toBe(FulfillmentType::PickupAtEvent)
        ->and($order->pickup_code)->toBeNull();
});

it('draws the code when a pickup at the event is paid, whichever way', function (): void {
    $brand = fulfillmentBrand();

    $card = pickupCodeCaseCardPaid($brand);
    $transfer = commerceBookPayment(pickupCodeOrder($brand, User::factory()->create()));

    expect($card->status)->toBe(OrderStatus::Paid)
        ->and($card->pickup_code)->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/')
        ->and($transfer->fresh()->pickup_code)->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/')
        ->and($transfer->fresh()->pickup_code)->not->toBe($card->pickup_code);
});

it('draws a code for pickup at the organiser too, the same mechanism', function (): void {
    $brand = fulfillmentBrand();

    $order = pickupCodeCaseCardPaid($brand, FulfillmentType::Pickup);

    expect($order->fulfillment_type)->toBe(FulfillmentType::Pickup)
        ->and($order->pickup_code)->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/');
});

it('draws no code for an order with nothing to collect', function (): void {
    $brand = fulfillmentBrand();

    $order = pickupCodeCaseCardPaid($brand, FulfillmentType::None);

    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($order->fulfillment_type)->toBe(FulfillmentType::None)
        ->and($order->pickup_code)->toBeNull()
        ->and(app(PickupCodes::class)->assign($order))->toBeNull();
});

it('keeps the code an order had when it is paid again after a reversal', function (): void {
    $brand = fulfillmentBrand();
    $order = pickupCodeCaseCardPaid($brand);
    $code = $order->pickup_code;

    // The money came back (ADR-0057): the same order settles a second time.
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    $second = Payment::factory()->create([
        'order_id' => $order->getKey(),
        'provider' => 'stripe',
        'amount' => $order->total_gross,
        'currency' => $order->currency,
    ]);
    app(RecordPaymentSuccess::class)->handle($second);

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->fresh()->pickup_code)->toBe($code);
});

it('draws again when a candidate is taken in the brand', function (): void {
    $brand = fulfillmentBrand();
    $taken = pickupCodeCaseCardPaid($brand);
    $order = pickupCodeOrder($brand, User::factory()->create());
    $draws = [$taken->pickup_code, 'ZZZZ-2222'];

    $code = (new PickupCodes(draw: function () use (&$draws): string {
        return array_shift($draws);
    }))->assign($order);

    expect($code)->toBe('ZZZZ-2222')
        ->and($order->fresh()->pickup_code)->toBe('ZZZZ-2222')
        ->and($draws)->toBe([]);
});

it('survives a race the pre-check missed: the unique index refuses, the payment goes on', function (): void {
    $brand = fulfillmentBrand();
    $order = pickupCodeOrder($brand, User::factory()->create());
    $draws = ['AAAA-2222', 'BBBB-3333'];
    $raced = false;

    // The competing writer lands between the pre-check and the write.
    Order::saving(function (Order $saving) use (&$raced, $brand): void {
        if (! $raced && $saving->pickup_code === 'AAAA-2222') {
            $raced = true;
            $rival = Order::factory()->make();
            $rival->brand_id = $brand->getKey();
            $rival->pickup_code = 'AAAA-2222';
            DB::table('orders')->insert([...$rival->getAttributes(), 'id' => (string) Str::ulid(), 'billing_party' => null, 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $code = DB::transaction(fn (): ?string => (new PickupCodes(draw: function () use (&$draws): string {
        return array_shift($draws);
    }))->assign($order));

    // The transaction around it was not aborted, and the next candidate won.
    expect($raced)->toBeTrue()
        ->and($code)->toBe('BBBB-3333')
        ->and($order->fresh()->pickup_code)->toBe('BBBB-3333');
});

it('lets the same code exist in two brands but never twice in one', function (): void {
    $brand = fulfillmentBrand();
    $order = pickupCodeCaseCardPaid($brand);
    $other = Order::factory()->create();

    // Same brand: the unique index refuses it.
    expect(fn () => DB::transaction(fn () => Order::factory()->create()->forceFill(['pickup_code' => $order->pickup_code])->save()))
        ->toThrow(UniqueConstraintViolationException::class);

    // Another brand holds the very same code without a clash.
    $foreignBrand = Brand::factory()->create();
    $foreign = Order::factory()->make();
    $foreign->brand_id = $foreignBrand->getKey();
    $foreign->pickup_code = $order->pickup_code;
    $foreign->save();

    expect($foreign->fresh()->pickup_code)->toBe($order->pickup_code)
        ->and($other->pickup_code)->toBeNull();
});

it('gives orders paid as pickup orders before the migration their code, and nobody else', function (): void {
    $brand = fulfillmentBrand();
    $atEvent = Order::factory()->paid()->create(['fulfillment_type' => FulfillmentType::PickupAtEvent]);
    $atOrganiser = Order::factory()->paid()->create(['fulfillment_type' => FulfillmentType::Pickup]);
    $none = Order::factory()->paid()->create();
    $unpaid = Order::factory()->create(['fulfillment_type' => FulfillmentType::PickupAtEvent]);

    // Take the columns away and bring them back: the state of an instance
    // that held paid pickup orders (F5b) before F5c.
    $migration = require base_path('app-modules/commerce/database/migrations/2026_10_29_100000_add_pickup_code_and_reminder_to_orders_table.php');
    $migration->down();
    $migration->up();

    $code = fn (Order $order): ?string => DB::table('orders')->where('id', $order->getKey())->value('pickup_code');

    expect($code($atEvent))->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/')
        ->and($code($atOrganiser))->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/')
        ->and($code($atOrganiser))->not->toBe($code($atEvent))
        ->and($code($none))->toBeNull()
        ->and($code($unpaid))->toBeNull();
});
