<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Actions\AmendRegistration;
use Konventix\Registration\Actions\CancelRegistration;
use Konventix\Registration\Actions\DecideEntryConditionAssertion;
use Konventix\Registration\Actions\RejectRegistration;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Enums\EntryConditionAssertionState;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\EntryConditionAssertion;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationAmendment;
use Konventix\Registration\Models\RegistrationType;

/**
 * ADR-0015 step 2 for the decisions an organiser takes on a registration
 * (addendum §2.2, R11): reject, cancel, amend and judge an entry
 * condition. One denial per Action (audited, logged, nothing written), one
 * allow per Action inside a resolved console scope, and the row half: a
 * system actor passes, a request without a console scope is refused, a
 * registration of a brand outside the scope is a not-found. No UI rejects,
 * cancels or amends yet; the console's decide route stays pinned by
 * EntryConditionVerificationTest.
 *
 * Helpers are prefixed `regDecision`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 *
 * @return array{0: EntryCondition, 1: Registration}
 */
function regDecisionDeclared(): array
{
    $condition = EntryCondition::factory()->student()->create();
    $type = RegistrationType::factory()->create();
    $type->entryConditions()->attach($condition->id, ['position' => 0]);

    return [$condition, app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), entryConditionSubmission([$condition->id]))];
}

it('refuses RejectRegistration without the capability, audited', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create();

    registrationAssertDenied(RejectRegistration::class, $registration, (string) Str::ulid(), 'not-eligible');

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('refuses CancelRegistration without the capability, audited', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create();

    registrationAssertDenied(CancelRegistration::class, $registration, (string) Str::ulid(), 'plans-changed');

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('refuses AmendRegistration without the capability, audited', function (): void {
    $this->withBrand();
    $registration = app(SubmitRegistration::class)->handle(RegistrationType::factory()->create(), (string) Str::ulid(), emptySubmission());

    registrationAssertDenied(AmendRegistration::class, $registration, [new GrantData(kind: GrantKind::Admission, role: 'exhibitor_crew', quantity: 1)]);

    expect(RegistrationAmendment::withoutBrandScope()->count())->toBe(0);
});

it('refuses DecideEntryConditionAssertion without the capability, audited', function (): void {
    $this->withBrand();
    [$condition, $registration] = regDecisionDeclared();

    registrationAssertDenied(DecideEntryConditionAssertion::class, $registration, $condition, EntryConditionAssertionState::Verified, (string) Str::ulid());

    expect(EntryConditionAssertion::withoutBrandScope()->sole()->state)->toBe(EntryConditionAssertionState::Asserted);
});

it('lets a console desk reject, cancel, amend and decide in its brand through the dispatcher', function (): void {
    $brand = $this->withBrand();
    [$operator, $desk] = registrationConsoleOperator($brand);
    $submitted = Registration::factory()->create();
    $toCancel = Registration::factory()->create();
    $confirmed = app(SubmitRegistration::class)->handle(RegistrationType::factory()->create(), (string) Str::ulid(), emptySubmission());
    [$condition, $declared] = regDecisionDeclared();

    registrationConsoleSignIn($operator, $desk);
    $dispatcher = app(ActionDispatcher::class);
    $deskId = (string) $desk->getKey();

    $dispatcher->dispatch(RejectRegistration::class, $submitted, $deskId, 'not-eligible');
    $dispatcher->dispatch(CancelRegistration::class, $toCancel, $deskId, 'plans-changed');
    $amendment = $dispatcher->dispatch(AmendRegistration::class, $confirmed, [new GrantData(kind: GrantKind::Admission, role: 'exhibitor_crew', quantity: 1)]);
    $dispatcher->dispatch(DecideEntryConditionAssertion::class, $declared, $condition, EntryConditionAssertionState::Verified, $deskId);

    expect($submitted->fresh()->status)->toBe(RegistrationStatus::Rejected)
        ->and($toCancel->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($amendment)->toBeInstanceOf(RegistrationAmendment::class)
        ->and(EntryConditionAssertion::withoutBrandScope()->sole()->state)->toBe(EntryConditionAssertionState::Verified);
});

it('lets a system actor cancel without a console scope, as the cascades do', function (): void {
    $this->withBrand();
    $registration = Registration::factory()->create();

    app(ActionDispatcher::class)->as(Actor::system('registration:test'))->dispatch(CancelRegistration::class, $registration, null, 'order_refunded');

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled);
});

it('refuses a person whose request never resolved a console scope', function (): void {
    $brand = $this->withBrand();
    [$operator, $desk] = registrationConsoleOperator($brand);
    $registration = Registration::factory()->create();
    registrationConsoleSignIn($operator, $desk, resolveScope: false);

    expect(fn () => app(ActionDispatcher::class)->dispatch(RejectRegistration::class, $registration, (string) $desk->getKey(), 'not-eligible'))
        ->toThrow(AuthorizationDenied::class);
    expect($registration->fresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('answers a registration of another operator\'s brand with a not-found', function (): void {
    $brand = $this->withBrand();
    [$operator, $desk] = registrationConsoleOperator($brand);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'reg-decision-foreign']);
    $this->withBrand($foreign);
    $registration = Registration::factory()->create();
    $this->withBrand($brand);
    registrationConsoleSignIn($operator, $desk);

    expect(fn () => app(ActionDispatcher::class)->dispatch(RejectRegistration::class, $registration, (string) $desk->getKey(), 'not-eligible'))
        ->toThrow(ModelNotFoundException::class);
    expect($registration->fresh()->status)->toBe(RegistrationStatus::Submitted);
});
