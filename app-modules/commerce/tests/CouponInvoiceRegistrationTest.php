<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLineDiscount;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Identity\Models\User;
use Konventix\Platform\Pricing\CouponQuote;
use Konventix\Registration\Actions\ApproveRegistration;
use Konventix\Registration\Actions\JoinWaitlist;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\WaitlistState;
use Konventix\Registration\Exceptions\QuotaExhaustedException;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * Coupons spec §6 and §8 (#440): an invoice-settled registration reserves
 * its codes at submission and Commerce prices them when the order is
 * placed — at approval for these types. `invoiceSettled()` is 250.00 net,
 * displayed net, standard rate: 297.50 gross.
 */
function invoiceCouponOf(array $attributes = []): Coupon
{
    return Coupon::factory()->create(array_merge([
        'name' => 'Early bird',
        'kind' => CouponKind::Percent,
        'value' => '20.00',
        'combinable' => true,
        'starts_at' => now()->subDay(),
        'ends_at' => null,
        'min_order_gross' => null,
        'max_uses' => null,
        'max_uses_per_person' => null,
        'max_units_per_order' => null,
        'disabled_at' => null,
        'archived_at' => null,
    ], $attributes));
}

function invoiceCouponCode(Coupon $coupon, string $code = 'EARLY20', ?string $ownerUserId = null): CouponCode
{
    return CouponCode::factory()->create([
        'coupon_id' => $coupon->getKey(),
        'code' => $code,
        'owner_user_id' => $ownerUserId,
        'max_uses' => null,
        'disabled_at' => null,
    ]);
}

/** @param list<string> $codes */
function invoiceCouponSubmission(array $codes): SubmitRegistrationData
{
    return new SubmitRegistrationData(
        organizationName: 'Musterfirma GmbH',
        billingRecipientName: 'Erika Musterfrau',
        billingEmail: 'rechnung@musterfirma.example',
        billingAddressLine: 'Musterstraße 1',
        billingPostalCode: '18439',
        billingCity: 'Stralsund',
        billingCountryCode: 'DE',
        couponCodes: $codes,
    );
}

beforeEach(function (): void {
    paidInvoiceBrand();
    Queue::fake();
});

it('reserves the code at submission and prices it into the order placed at approval', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    $coupon = invoiceCouponOf();
    invoiceCouponCode($coupon);
    $type = RegistrationType::factory()->invoiceSettled()->create();

    $registration = app(SubmitRegistration::class)->handle($type, (string) $user->getKey(), invoiceCouponSubmission(['early20']));

    $reserved = CouponRedemption::query()->sole();
    expect($reserved->registration_id)->toBe($registration->id)
        ->and($reserved->order_id)->toBeNull()
        ->and($reserved->state)->toBe(CouponRedemptionState::Reserved)
        ->and($reserved->discount_net)->toBe('50.00');

    app(ApproveRegistration::class)->handle($registration, (string) Str::ulid());

    $order = Order::query()->where('settles_id', $registration->id)->sole();
    $line = $order->lines()->sole();

    expect($order->total_net)->toBe('200.00')
        ->and($order->total_tax)->toBe('38.00')
        ->and($order->total_gross)->toBe('238.00')
        ->and($order->status)->toBe(OrderStatus::Pending)
        ->and($line->unit_amount_net)->toBe('250.00')
        ->and($line->discount_net)->toBe('50.00')
        ->and($line->line_net)->toBe('200.00')
        ->and($reserved->fresh()->order_id)->toBe($order->id)
        ->and($reserved->fresh()->discount_gross)->toBe('59.50')
        ->and(Invoice::query()->where('order_id', $order->id)->sole()->total_gross)->toBe('238.00');

    $discount = OrderLineDiscount::query()->sole();
    expect($discount->order_line_id)->toBe($line->id)
        ->and($discount->coupon_redemption_id)->toBe($reserved->id)
        ->and($discount->discount_net)->toBe('50.00')
        ->and($discount->discount_gross)->toBe('59.50');
});

it('refuses a used-up code as a form error and creates nothing', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    $coupon = invoiceCouponOf(['max_uses' => 1]);
    $code = invoiceCouponCode($coupon);
    CouponRedemption::factory()->create([
        'coupon_id' => $coupon->getKey(),
        'coupon_code_id' => $code->getKey(),
        'payer_user_id' => (string) Str::ulid(),
        'state' => CouponRedemptionState::Spent,
        'discount_net' => '50.00',
        'discount_gross' => '59.50',
        'currency' => 'EUR',
    ]);
    $type = RegistrationType::factory()->invoiceSettled()->create();

    expect(fn () => app(SubmitRegistration::class)->handle($type, (string) $user->getKey(), invoiceCouponSubmission(['EARLY20'])))
        ->toThrow(ValidationException::class);

    expect(Registration::query()->count())->toBe(0)
        ->and(CouponRedemption::query()->count())->toBe(1);
});

it('still applies a coupon that expired between reservation and approval', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    invoiceCouponCode(invoiceCouponOf(['ends_at' => now()->addDay()]));
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $registration = app(SubmitRegistration::class)->handle($type, (string) $user->getKey(), invoiceCouponSubmission(['EARLY20']));

    $this->travel(3)->days();
    app(ApproveRegistration::class)->handle($registration, (string) Str::ulid());

    expect(Order::query()->where('settles_id', $registration->id)->sole()->total_gross)->toBe('238.00');
});

it('pays a fully discounted invoice order at placement, without any provider', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    invoiceCouponCode(invoiceCouponOf(['value' => '100.00']), 'FREEPASS');
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $registration = app(SubmitRegistration::class)->handle($type, (string) $user->getKey(), invoiceCouponSubmission(['FREEPASS']));

    app(ApproveRegistration::class)->handle($registration, (string) Str::ulid());

    $order = Order::query()->where('settles_id', $registration->id)->sole();
    $payment = Payment::withoutBrandScope()->where('order_id', $order->id)->sole();

    expect($order->total_gross)->toBe('0.00')
        ->and($order->status)->toBe(OrderStatus::Paid)
        ->and($payment->provider)->toBe(SettlementAccount::PROVIDER_NONE)
        ->and($payment->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->amount)->toBe('0.00')
        ->and(Invoice::query()->where('order_id', $order->id)->sole()->isPaid())->toBeTrue()
        ->and(CouponRedemption::query()->sole()->state)->toBe(CouponRedemptionState::Spent);
});

it('carries a waitlist entry\'s reservation to the registration it converts into', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    invoiceCouponCode(invoiceCouponOf());
    $quota = Quota::factory()->withCapacity(0)->create();
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $type->quotas()->attach($quota);
    $submission = invoiceCouponSubmission(['EARLY20']);

    // What RegistrationController::store() does on a sold-out type.
    try {
        app(SubmitRegistration::class)->handle($type, (string) $user->getKey(), $submission);
    } catch (QuotaExhaustedException) {
        $entry = app(JoinWaitlist::class)->handle($type, (string) $user->getKey(), $submission);
    }

    $reserved = CouponRedemption::query()->sole();
    expect($reserved->waitlist_entry_id)->toBe($entry->id)
        ->and($reserved->registration_id)->toBeNull();

    $entry->forceFill(['state' => WaitlistState::Offered, 'offer_expires_at' => now()->addDay()])->save();
    $registration = app(SubmitRegistration::class)->handle($type, (string) $user->getKey(), invoiceCouponSubmission([]), fromWaitlist: $entry);

    expect($reserved->fresh()->registration_id)->toBe($registration->id);

    app(ApproveRegistration::class)->handle($registration, (string) Str::ulid());

    expect(Order::query()->where('settles_id', $registration->id)->sole()->total_gross)->toBe('238.00')
        ->and($reserved->fresh()->order_id)->not->toBeNull();
});

it('quotes the discount on the type\'s own display basis, refusing an unknown code by name', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    invoiceCouponCode(invoiceCouponOf());
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $line = [
        'event_id' => $type->event_id,
        'registration_type_id' => $type->id,
        'quantity' => 1,
        'unit_amount_net' => '250.00',
        'tax_class' => 'standard',
        'display' => 'net',
    ];

    $good = app(CouponQuote::class)->quote($type->brand_id, (string) $user->getKey(), [' early20 '], [$line]);
    $bad = app(CouponQuote::class)->quote($type->brand_id, (string) $user->getKey(), ['NOPE'], [$line]);

    expect($good->ok)->toBeTrue()
        ->and($good->discountGross)->toBe('59.50')
        ->and($good->totalGross)->toBe('238.00')
        ->and($bad->ok)->toBeFalse()
        ->and($bad->refusals)->toBe(['NOPE' => CouponRefusal::Unknown->message()]);
});

it('offers the person\'s own codes for this type on the form, and nobody else\'s', function (): void {
    $user = User::factory()->create();
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $coupon = invoiceCouponOf(['name' => 'Summer LAN regulars']);
    invoiceCouponCode($coupon, 'MINE0001', (string) $user->getKey());
    invoiceCouponCode($coupon, 'THEIRS01', (string) User::factory()->create()->getKey());

    $this->actingAs($user)
        ->get("/events/{$type->event_id}/register/{$type->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('registration/Register')
            ->where('couponSlots.0.component', 'commerce/RegistrationCouponCodes')
            ->where('couponSlots.0.props.mode', 'field')
            ->where('couponSlots.0.props.showField', false)
            ->has('couponSlots.0.props.available', 1)
            ->where('couponSlots.0.props.available.0.code', 'MINE0001'));
});
