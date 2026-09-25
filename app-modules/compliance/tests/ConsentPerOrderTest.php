<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Commerce\Events\CheckoutConsentGiven;
use Konventix\Compliance\Actions\GrantConsent;
use Konventix\Compliance\Actions\WithdrawConsent;
use Konventix\Compliance\Enums\LawfulBasis;
use Konventix\Compliance\Events\ConsentWithdrawn;
use Konventix\Compliance\Gdpr\ComplianceGdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Models\Brand;

/**
 * #192: a checkout consent is the evidence for the order it authorised, so
 * GrantConsent is idempotent per (subject, live version, order) when the
 * snapshot names an order, and per (subject, live version) as before when
 * it does not (signup, consent screen, registration, import).
 */
function consentPerOrderVersion(LawfulBasis $basis = LawfulBasis::Consent): PolicyVersion
{
    return PolicyVersion::factory()
        ->for(Policy::factory()->terms())
        ->published()
        ->create(['lawful_basis' => $basis]);
}

function consentPerOrderGrant(string $subjectId, PolicyVersion $version, ?array $bindingContext = null, string $captureContext = 'checkout', ?Carbon $grantedAt = null): Consent
{
    return app(GrantConsent::class)($subjectId, $version, $captureContext, $grantedAt, bindingContext: $bindingContext);
}

it('writes one row per order under the same version', function (): void {
    $this->withBrand();
    $version = consentPerOrderVersion();
    $subject = (string) Str::ulid();
    $a = (string) Str::ulid();
    $b = (string) Str::ulid();

    $first = consentPerOrderGrant($subject, $version, ['order_id' => $a]);
    $second = consentPerOrderGrant($subject, $version, ['order_id' => $b]);

    // Two orders, two declarations: two rows, each carrying its order.
    $rows = Consent::query()->where('subject_id', $subject)->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->map(fn (Consent $c): mixed => $c->binding_context['order_id'])->sort()->values()->all())
        ->toBe(collect([$a, $b])->sort()->values()->all())
        ->and($first->wasRecentlyCreated)->toBeTrue()
        ->and($second->wasRecentlyCreated)->toBeTrue();
});

it('keeps a double-submitted checkout of the same order to one row', function (): void {
    $this->withBrand();
    $version = consentPerOrderVersion();
    $subject = (string) Str::ulid();
    $a = (string) Str::ulid();

    $first = consentPerOrderGrant($subject, $version, ['order_id' => $a]);
    $second = app(GrantConsent::class)($subject, $version, 'checkout', bindingContext: ['order_id' => $a]);

    expect(Consent::query()->where('subject_id', $subject)->count())->toBe(1)
        ->and($second->id)->toBe($first->id)
        ->and($second->wasRecentlyCreated)->toBeFalse();
});

it('does not let a consent without an order stand in for an order', function (): void {
    $this->withBrand();
    $version = consentPerOrderVersion();
    $subject = (string) Str::ulid();

    consentPerOrderGrant($subject, $version, captureContext: 'consent_form');
    consentPerOrderGrant($subject, $version, ['order_id' => (string) Str::ulid()]);

    // The order-less row cannot prove agreement for that purchase: 1 + 1.
    expect(Consent::query()->where('subject_id', $subject)->count())->toBe(2);
});

it('lets any live row satisfy a grant that names no order, as before', function (): void {
    $this->withBrand();
    $version = consentPerOrderVersion();
    $subject = (string) Str::ulid();
    $a = (string) Str::ulid();

    $order = consentPerOrderGrant($subject, $version, ['order_id' => $a]);
    $signup = consentPerOrderGrant($subject, $version, captureContext: 'signup');

    expect(Consent::query()->where('subject_id', $subject)->count())->toBe(1)
        ->and($signup->id)->toBe($order->id);

    // A registration's snapshot always carries the key, null: "no order".
    $registration = consentPerOrderGrant($subject, $version, ['order_id' => null, 'registration_id' => (string) Str::ulid()], 'registration');

    expect(Consent::query()->where('subject_id', $subject)->count())->toBe(1)
        ->and($registration->id)->toBe($order->id);
});

it('writes a fresh row for the same order after a withdrawal', function (): void {
    $this->withBrand();
    $version = consentPerOrderVersion();
    $subject = (string) Str::ulid();
    $a = (string) Str::ulid();

    $first = consentPerOrderGrant($subject, $version, ['order_id' => $a]);
    app(WithdrawConsent::class)->withdrawImmediately($first);
    consentPerOrderGrant($subject, $version, ['order_id' => $a]);

    $rows = Consent::query()->where('subject_id', $subject)->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->filter(fn (Consent $c): bool => $c->withdrawn_at !== null))->toHaveCount(1);
});

it('withdraws every live row of the version in the brand, and only that brand', function (): void {
    $brandA = $this->withBrand(Brand::factory()->create());
    $version = PolicyVersion::factory()
        ->for(Policy::factory()->operatorWide()->terms())
        ->operatorWide()
        ->published()
        ->create(['lawful_basis' => LawfulBasis::Consent]);
    $subject = (string) Str::ulid();

    $firstOfA = consentPerOrderGrant($subject, $version, ['order_id' => (string) Str::ulid()]);
    $secondOfA = consentPerOrderGrant($subject, $version, ['order_id' => (string) Str::ulid()]);

    $this->withBrand(Brand::factory()->create());
    $ofB = consentPerOrderGrant($subject, $version, ['order_id' => (string) Str::ulid()]);

    Event::fake([ConsentWithdrawn::class]);

    app(WithdrawConsent::class)($firstOfA);

    // Two live rows in brand A, one in brand B: A's two withdraw, B's stays.
    expect($firstOfA->refresh()->withdrawn_at)->not->toBeNull()
        ->and(Consent::withoutBrandScope()->findOrFail($secondOfA->id)->withdrawn_at)->not->toBeNull()
        ->and(Consent::withoutBrandScope()->findOrFail($ofB->id)->withdrawn_at)->toBeNull()
        ->and($firstOfA->brand_id)->toBe($brandA->id)
        ->and(Event::dispatched(ConsentWithdrawn::class))->toHaveCount(2);
});

it('exports the order a checkout consent was given for', function (): void {
    $this->withBrand();
    $subject = (string) Str::ulid();
    $a = (string) Str::ulid();

    consentPerOrderGrant($subject, consentPerOrderVersion(), ['order_id' => $a], grantedAt: Carbon::parse('2026-09-25 10:00'));
    consentPerOrderGrant($subject, PolicyVersion::factory()->for(Policy::factory())->published()->create(), captureContext: 'signup', grantedAt: Carbon::parse('2026-09-25 11:00'));

    $consents = (new ComplianceGdprHandler)->exportFor(SubjectRef::forUser($subject))['consents'];

    // Ordered by granted_at: the checkout row (10:00) names its order, the signup row (11:00) none.
    expect(array_column($consents, 'order_id'))->toBe([$a, null]);
});

it('counts people, not rows, on the policy editor', function (): void {
    [, $admin] = complianceOperator();
    $this->withBrand();
    $version = consentPerOrderVersion();
    $one = (string) Str::ulid();

    consentPerOrderGrant($one, $version, ['order_id' => (string) Str::ulid()]);
    consentPerOrderGrant($one, $version, ['order_id' => (string) Str::ulid()]);
    consentPerOrderGrant((string) Str::ulid(), $version, ['order_id' => (string) Str::ulid()]);

    // 3 rows, 2 distinct subjects.
    $this->actingAs($admin)
        ->get("http://admin.compliance.test/admin/policies/{$version->policy_id}/edit")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('versions.0.consents', 2));
});

it('turns two checkout events for two orders into two rows each carrying its order', function (): void {
    $brand = $this->withBrand();
    consentPerOrderVersion();
    $subject = (string) Str::ulid();
    $a = (string) Str::ulid();
    $b = (string) Str::ulid();

    event(new CheckoutConsentGiven($brand->getKey(), $subject, 'checkout', now()->toIso8601String(), [], orderId: $a));
    event(new CheckoutConsentGiven($brand->getKey(), $subject, 'checkout', now()->toIso8601String(), [], orderId: $b));

    // One published text x two orders = two rows; the policy is bound to
    // nothing, so neither row names a binding.
    $rows = Consent::query()->where('subject_id', $subject)->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->map(fn (Consent $c): mixed => $c->binding_context['order_id'])->sort()->values()->all())
        ->toBe(collect([$a, $b])->sort()->values()->all())
        ->and($rows->pluck('policy_binding_id')->unique()->all())->toBe([null]);
});

it('lets the event\'s order id win over the bag\'s', function (): void {
    $brand = $this->withBrand();
    consentPerOrderVersion();
    $subject = (string) Str::ulid();
    $a = (string) Str::ulid();

    event(new CheckoutConsentGiven($brand->getKey(), $subject, 'checkout', now()->toIso8601String(), ['order_id' => 'stale'], orderId: $a));

    // Commerce owns the order id, and the event's own field is its answer.
    expect(Consent::query()->where('subject_id', $subject)->sole()->binding_context['order_id'])->toBe($a);
});
