<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\Models\User;
use Konventix\Platform\Pricing\CouponQuote;
use Konventix\Platform\Pricing\CouponQuoteResult;
use Konventix\Platform\Pricing\NoCouponQuote;
use Konventix\Registration\Actions\JoinWaitlist;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\WaitlistState;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;

/**
 * Coupons spec §6 (#440): an invoice-settled type takes its codes on the
 * form and reserves them through Platform's `CouponQuote` — Registration
 * never learns what a coupon is (ADR-0004).
 */
final class CouponSubmissionTestQuote implements CouponQuote
{
    /** @var list<array<string, mixed>> */
    public array $reserves = [];

    /** @var list<array<string, mixed>> */
    public array $quotes = [];

    public function __construct(public CouponQuoteResult $answer) {}

    public function quote(string $brandId, string $userId, array $codes, array $lines): CouponQuoteResult
    {
        $this->quotes[] = compact('brandId', 'userId', 'codes', 'lines');

        return $this->answer;
    }

    public function reserve(string $brandId, string $userId, array $codes, array $lines, ?string $registrationId, ?string $waitlistEntryId): CouponQuoteResult
    {
        $this->reserves[] = compact('brandId', 'userId', 'codes', 'lines', 'registrationId', 'waitlistEntryId');

        return $this->answer;
    }
}

function couponSubmissionFake(bool $ok = true): CouponSubmissionTestQuote
{
    $fake = new CouponSubmissionTestQuote(new CouponQuoteResult(
        ok: $ok,
        refusals: $ok ? [] : ['EARLY20' => 'This code has been used up.'],
        discountGross: $ok ? '59.50' : '0.00',
        totalGross: $ok ? '238.00' : '297.50',
    ));
    app()->instance(CouponQuote::class, $fake);

    return $fake;
}

/** @param list<string> $codes */
function couponSubmissionData(array $codes, int $quantity = 1): SubmitRegistrationData
{
    return new SubmitRegistrationData(
        organizationName: 'Musterfirma GmbH',
        billingRecipientName: 'Erika Musterfrau',
        billingEmail: 'rechnung@musterfirma.example',
        billingAddressLine: 'Musterstraße 1',
        billingPostalCode: '18439',
        billingCity: 'Stralsund',
        billingCountryCode: 'DE',
        quantity: $quantity,
        couponCodes: $codes,
    );
}

it('reserves an invoice type\'s codes against the new registration, priced at the type\'s line', function (): void {
    $brand = $this->withBrand();
    $fake = couponSubmissionFake();
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $userId = (string) Str::ulid();

    $registration = app(SubmitRegistration::class)->handle($type, $userId, couponSubmissionData(['early20']));

    expect($fake->reserves)->toHaveCount(1)
        ->and($fake->reserves[0])->toBe([
            'brandId' => (string) $brand->getKey(),
            'userId' => $userId,
            'codes' => ['early20'],
            'lines' => [[
                'event_id' => $type->event_id,
                'registration_type_id' => $type->id,
                'quantity' => 1,
                'unit_amount_net' => '250.00',
                'tax_class' => 'standard',
                'display' => 'net',
            ]],
            'registrationId' => $registration->id,
            'waitlistEntryId' => null,
        ]);
});

it('refuses the submission and creates nothing when a code is refused', function (): void {
    $this->withBrand();
    couponSubmissionFake(ok: false);
    $type = RegistrationType::factory()->invoiceSettled()->create();

    expect(fn () => app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), couponSubmissionData(['EARLY20'])))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toBe(['couponCodes.0' => ['EARLY20: This code has been used up.']]);
        });

    expect(Registration::query()->count())->toBe(0);
});

it('reports every refused code, one error each, not just the first (#443)', function (): void {
    $this->withBrand();
    app()->instance(CouponQuote::class, new CouponSubmissionTestQuote(new CouponQuoteResult(
        ok: false,
        refusals: ['EARLY20' => 'This code has been used up.', 'OLD10' => 'This code has expired.'],
        discountGross: '0.00',
        totalGross: '297.50',
    )));
    $type = RegistrationType::factory()->invoiceSettled()->create();

    expect(fn () => app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), couponSubmissionData(['EARLY20', 'OLD10'])))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toBe([
                'couponCodes.0' => ['EARLY20: This code has been used up.'],
                'couponCodes.1' => ['OLD10: This code has expired.'],
            ]);
        });
});

it('ignores codes on a type that is not invoice-settled — the cart takes those', function (): void {
    $this->withBrand();
    $fake = couponSubmissionFake();
    $type = RegistrationType::factory()->create(); // free

    app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), couponSubmissionData(['EARLY20']));

    expect($fake->reserves)->toBe([]);
});

it('reserves a queued submission\'s codes against the waitlist entry, for one unit at the pinned price', function (): void {
    $this->withBrand();
    $fake = couponSubmissionFake();
    $quota = Quota::factory()->withCapacity(0)->create();
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $type->quotas()->attach($quota);

    $entry = app(JoinWaitlist::class)->handle($type, (string) Str::ulid(), couponSubmissionData(['EARLY20'], quantity: 3));

    expect($fake->reserves)->toHaveCount(1)
        ->and($fake->reserves[0]['registrationId'])->toBeNull()
        ->and($fake->reserves[0]['waitlistEntryId'])->toBe($entry->id)
        ->and($fake->reserves[0]['lines'][0]['quantity'])->toBe(1)
        ->and($fake->reserves[0]['lines'][0]['unit_amount_net'])->toBe('250.00');
});

it('rolls the waitlist entry back when its code is refused', function (): void {
    $this->withBrand();
    couponSubmissionFake(ok: false);
    $quota = Quota::factory()->withCapacity(0)->create();
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $type->quotas()->attach($quota);

    expect(fn () => app(JoinWaitlist::class)->handle($type, (string) Str::ulid(), couponSubmissionData(['EARLY20'])))
        ->toThrow(ValidationException::class);

    expect(WaitlistEntry::query()->count())->toBe(0);
});

it('reserves nothing on a waitlist conversion — the entry\'s reservation moves instead', function (): void {
    $this->withBrand();
    $fake = couponSubmissionFake();
    $quota = Quota::factory()->withCapacity(0)->create();
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $type->quotas()->attach($quota);
    $userId = (string) Str::ulid();
    $entry = app(JoinWaitlist::class)->handle($type, $userId, couponSubmissionData(['EARLY20']));
    $entry->forceFill(['state' => WaitlistState::Offered, 'offer_expires_at' => now()->addDay()])->save();

    app(SubmitRegistration::class)->handle($type, $userId, couponSubmissionData(['EARLY20']), fromWaitlist: $entry);

    expect($fake->reserves)->toHaveCount(1); // the join only
});

it('answers the preview through the contract for an invoice type, and 404s for any other', function (): void {
    $this->withBrand();
    $fake = couponSubmissionFake();
    $user = User::factory()->create();
    $invoice = RegistrationType::factory()->invoiceSettled()->create();
    $free = RegistrationType::factory()->create();

    $this->actingAs($user)
        ->postJson("/events/{$invoice->event_id}/register/{$invoice->id}/coupon-preview", ['couponCodes' => ['early20'], 'quantity' => 1])
        ->assertOk()
        ->assertExactJson(['ok' => true, 'refusals' => [], 'discountGross' => '59.50', 'totalGross' => '238.00']);

    expect($fake->quotes[0]['userId'])->toBe((string) $user->getKey());

    $this->actingAs($user)
        ->postJson("/events/{$free->event_id}/register/{$free->id}/coupon-preview", ['couponCodes' => ['early20']])
        ->assertNotFound();
});

it('refuses every code when Commerce is not bound', function (): void {
    $result = (new NoCouponQuote)->quote((string) Str::ulid(), (string) Str::ulid(), ['A', 'B'], []);

    expect($result->ok)->toBeFalse()
        ->and(array_keys($result->refusals))->toBe(['A', 'B']);
});
