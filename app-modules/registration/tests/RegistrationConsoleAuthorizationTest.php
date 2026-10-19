<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Registration\Actions\ApproveRegistration;
use Konventix\Registration\Actions\DecideEntryConditionAssertion;
use Konventix\Registration\Actions\ExportRegistrations;
use Konventix\Registration\Actions\ReduceRegistrationQuantity;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Enums\EntryConditionAssertionState;
use Konventix\Registration\Enums\EntryConditionDecisionSource;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Events\RegistrationApproved;
use Konventix\Registration\Exceptions\QuantityReductionRefusedException;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\EntryConditionAssertion;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\EventRegistrationStatsQuery;
use Konventix\Registration\Queries\RegistrationEntryConditionsQuery;
use Konventix\Registration\Queries\RegistrationExportQuery;
use Konventix\Registration\Queries\RegistrationsQuery;
use Konventix\Registration\Stats\EventRegistrationStats;

/**
 * ADR-0015 for the registrations console (addendum §2.2, §2.3, Task 4a):
 * one denial per Action (audited and logged, nothing written), one allow per
 * Action through the dispatcher inside a resolved console scope, the row half
 * (a brand user and a sibling brand), the four Queries' capability and
 * narrowing, the §5 #3 order of finder and write capability, the R3 flags
 * and the two audits that moved into Actions (R9). The pages themselves stay
 * pinned by RegistrationAdminTest, RegistrationQuantityTest,
 * EntryConditionVerificationTest and RegistrationStatsTest.
 *
 * Helpers prefixed `regConsoleAuth`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function regConsoleAuthApprovable(): Registration
{
    return Registration::factory()->forType(RegistrationType::factory()->requiringApproval()->create())->create();
}

/**
 * A registration that declared one student condition its type demands.
 *
 * @return array{0: EntryCondition, 1: Registration}
 */
function regConsoleAuthDeclared(): array
{
    $condition = EntryCondition::factory()->student()->create();
    $type = RegistrationType::factory()->create();
    $type->entryConditions()->attach($condition->id, ['position' => 0]);

    $registration = app(SubmitRegistration::class)->handle(
        $type,
        (string) User::factory()->create()->getKey(),
        entryConditionSubmission([$condition->id]),
    );

    return [$condition, $registration];
}

/** A confirmed registration of `$quantity` units of a type that grants nothing, so a reduction revokes nothing. */
function regConsoleAuthReducible(int $quantity = 3): Registration
{
    return Registration::factory()
        ->forType(RegistrationType::factory()->withGrants([])->create())
        ->confirmed()
        ->quantity($quantity)
        ->create();
}

/**
 * @return array{brand: string|null, event: null, status: null, search: null}
 */
function regConsoleAuthFilters(?string $brandId = null): array
{
    return ['brand' => $brandId, 'event' => null, 'status' => null, 'search' => null];
}

it('refuses ApproveRegistration without approve-registrations, audited and logged', function (): void {
    $this->withBrand();
    $registration = regConsoleAuthApprovable();

    registrationAssertDenied(ApproveRegistration::class, $registration, (string) Str::ulid());

    expect($registration->refresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('refuses DecideEntryConditionAssertion without verify-entry-conditions, audited and logged', function (): void {
    $this->withBrand();
    [$condition, $registration] = regConsoleAuthDeclared();

    registrationAssertDenied(DecideEntryConditionAssertion::class, $registration, $condition, EntryConditionAssertionState::Verified, null);

    expect(EntryConditionAssertion::withoutBrandScope()->sole()->state)->toBe(EntryConditionAssertionState::Asserted);
});

it('refuses ReduceRegistrationQuantity without reduce-registration-quantity, audited and logged, and writes no reduction audit', function (): void {
    $this->withBrand();
    $registration = regConsoleAuthReducible();

    registrationAssertDenied(ReduceRegistrationQuantity::class, $registration, 1, 'registrant-request');

    expect($registration->refresh()->quantity)->toBe(3)
        ->and(AuditLogEntry::query()->where('action', 'registration.quantity-reduced')->exists())->toBeFalse();
});

it('refuses ExportRegistrations without export-registrations, audited and logged', function (): void {
    $this->withBrand();

    registrationAssertDenied(ExportRegistrations::class, regConsoleAuthFilters(), 0);

    expect(AuditLogEntry::query()->where('action', 'registration.registrations.exported')->exists())->toBeFalse();
});

it('approves through the dispatcher for a holder of approve-registrations in the console scope', function (): void {
    $this->withBrand();
    [$operator, $admin] = registrationTypeOperator(['platform.access-admin', 'registration.approve-registrations']);
    $registration = regConsoleAuthApprovable();
    registrationConsoleSignIn($operator, $admin);

    app(ActionDispatcher::class)->dispatch(ApproveRegistration::class, $registration, (string) $admin->getKey());

    expect($registration->refresh()->status)->toBe(RegistrationStatus::Approved)
        ->and($registration->approved_by_user_id)->toBe((string) $admin->getKey());
});

it('decides a declaration through the dispatcher for a holder of verify-entry-conditions', function (): void {
    $this->withBrand();
    [$operator, $admin] = registrationTypeOperator(['platform.access-admin', 'registration.verify-entry-conditions']);
    [$condition, $registration] = regConsoleAuthDeclared();
    registrationConsoleSignIn($operator, $admin);

    app(ActionDispatcher::class)->dispatch(
        DecideEntryConditionAssertion::class,
        registration: $registration,
        condition: $condition,
        state: EntryConditionAssertionState::Verified,
        decidedByUserId: (string) $admin->getKey(),
    );

    $assertion = EntryConditionAssertion::withoutBrandScope()->sole();

    expect($assertion->state)->toBe(EntryConditionAssertionState::Verified)
        ->and($assertion->decided_via)->toBe(EntryConditionDecisionSource::Console)
        ->and($assertion->decided_by_user_id)->toBe((string) $admin->getKey());
});

it('reduces through the dispatcher and records the reduction audit as the person, after the write (R9)', function (): void {
    $this->withBrand();
    [$operator, $admin] = registrationTypeOperator(['platform.access-admin', 'registration.reduce-registration-quantity']);
    $registration = regConsoleAuthReducible(3);
    registrationConsoleSignIn($operator, $admin);

    app(ActionDispatcher::class)->dispatch(
        ReduceRegistrationQuantity::class,
        registration: $registration,
        units: 2,
        reasonCode: 'registrant-request',
        reasonNote: 'Two colleagues dropped out.',
        reducedByUserId: (string) $admin->getKey(),
    );

    $entry = AuditLogEntry::query()->where('action', 'registration.quantity-reduced')->sole();

    expect($registration->refresh()->quantity)->toBe(1)
        ->and($entry->actor_type)->toBe('user')
        ->and($entry->actor_id)->toBe((string) $admin->getKey())
        ->and($entry->subject_id)->toBe((string) $registration->getKey())
        ->and($entry->brand_id)->toBe((string) $registration->brand_id)
        ->and($entry->context['units'])->toBe(2)
        ->and($entry->context['previous_quantity'])->toBe(3)
        ->and($entry->context['new_quantity'])->toBe(1)
        ->and($entry->context['reason_note'])->toBe('Two colleagues dropped out.');
});

it('records no reduction audit when the reduction is refused', function (): void {
    $this->withBrand();
    [$operator, $admin] = registrationTypeOperator(['platform.access-admin', 'registration.reduce-registration-quantity']);
    $registration = regConsoleAuthReducible(1);
    registrationConsoleSignIn($operator, $admin);

    expect(fn () => app(ActionDispatcher::class)->dispatch(ReduceRegistrationQuantity::class, $registration, 1, 'registrant-request'))
        ->toThrow(QuantityReductionRefusedException::class);

    expect(AuditLogEntry::query()->where('action', 'registration.quantity-reduced')->exists())->toBeFalse();
});

it('records the export audit through ExportRegistrations as the person, with the filter and the row count (R9)', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = registrationTypeOperator(['platform.access-admin', 'registration.export-registrations']);
    registrationConsoleSignIn($operator, $admin);

    app(ActionDispatcher::class)->dispatch(ExportRegistrations::class, regConsoleAuthFilters((string) $brand->getKey()), 4);

    $entry = AuditLogEntry::query()->where('action', 'registration.registrations.exported')->sole();

    expect($entry->actor_id)->toBe((string) $admin->getKey())
        ->and($entry->context)->toBe(['brand' => (string) $brand->getKey(), 'event' => null, 'status' => null, 'search' => null, 'rows' => 4]);
});

it('refuses a console write on a registration of a brand outside the scope with a 404, and the flag says no', function (): void {
    $mine = $this->withBrand();
    $other = Brand::factory()->create(['slug' => 'reg-console-auth-other']);
    $this->withBrand($other);
    $foreign = regConsoleAuthApprovable();
    $this->withBrand($mine);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'registration.approve-registrations']);
    registrationConsoleSignIn(instanceOperator(), $user, (string) $mine->getKey());
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(ApproveRegistration::class, $foreign, (string) $user->getKey()))->toThrow(ModelNotFoundException::class)
        ->and($dispatcher->can(ApproveRegistration::class, $foreign))->toBeFalse()
        ->and($foreign->refresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('refuses an export whose brand filter names a brand outside the scope (addendum §2.2), and records nothing', function (): void {
    $mine = $this->withBrand();
    $other = Brand::factory()->create(['slug' => 'reg-console-auth-export']);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'registration.export-registrations']);
    registrationConsoleSignIn(instanceOperator(), $user, (string) $mine->getKey());
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(ExportRegistrations::class, regConsoleAuthFilters((string) $other->getKey()), 0))
        ->toThrow(AuthorizationDenied::class)
        ->and(AuditLogEntry::query()->where('action', 'registration.registrations.exported')->exists())->toBeFalse();

    $dispatcher->dispatch(ExportRegistrations::class, regConsoleAuthFilters((string) $mine->getKey()), 0);

    expect(AuditLogEntry::query()->where('action', 'registration.registrations.exported')->count())->toBe(1);
});

it('answers 403 to an operator user exporting with a ?brand= outside the console scope', function (): void {
    $this->withBrand();
    [, $exporter] = registrationTypeOperator(['platform.access-admin', 'registration.export-registrations']);
    Registration::factory()->count(2)->create();

    $this->actingAs($exporter)
        ->get('http://admin.regtypes.test/admin/registrations/export?brand='.(string) Str::ulid())
        ->assertForbidden();

    expect(AuditLogEntry::query()->where('action', 'registration.registrations.exported')->exists())->toBeFalse();
});

it('forces a brand user\'s selected brand on the export whatever ?brand= names', function (): void {
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.regconsole.test'])->save();
    $mine = Brand::factory()->for($operator)->create(['slug' => 'regconsole-export-mine']);
    $other = Brand::factory()->for($operator)->create(['slug' => 'regconsole-export-other']);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'registration.export-registrations']);

    $this->withBrand($other);
    Registration::factory()->create();
    $this->withBrand($mine);
    Registration::factory()->count(2)->create();

    $this->actingAs($user)
        ->withSession([ConsoleSelection::SESSION_BRAND => (string) $mine->getKey(), ConsoleSelection::SESSION_EVENT => null])
        ->get('http://admin.regconsole.test/admin/registrations/export?brand='.$other->getKey())
        ->assertOk();

    $entry = AuditLogEntry::query()->where('action', 'registration.registrations.exported')->sole();

    expect($entry->context['brand'])->toBe((string) $mine->getKey())
        ->and($entry->context['rows'])->toBe(2);
});

it('refuses a console registration Query without its capability, logged', function (string $query): void {
    Log::spy();
    $this->withBrand();
    [$operator, $nobody] = registrationTypeOperator(['platform.access-admin']);
    registrationConsoleSignIn($operator, $nobody);

    expect(fn () => app(ActionDispatcher::class)->query($query))->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged($query);
})->with([
    RegistrationsQuery::class,
    RegistrationExportQuery::class,
    RegistrationEntryConditionsQuery::class,
    EventRegistrationStatsQuery::class,
]);

it('narrows the registration Queries to the console scope whatever brands the caller names', function (): void {
    $mine = $this->withBrand();
    $own = Registration::factory()->create();
    $other = Brand::factory()->create(['slug' => 'reg-console-auth-narrow']);
    $this->withBrand($other);
    $foreign = Registration::factory()->create();
    $this->withBrand($mine);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'registration.view-registrations', 'registration.export-registrations']);
    registrationConsoleSignIn(instanceOperator(), $user, (string) $mine->getKey());
    $dispatcher = app(ActionDispatcher::class);
    $both = [(string) $mine->getKey(), (string) $other->getKey()];

    expect($dispatcher->query(RegistrationsQuery::class, $both)->pluck('id')->all())->toBe([$own->id])
        ->and($dispatcher->query(RegistrationExportQuery::class, $both)->pluck('id')->all())->toBe([$own->id])
        ->and($dispatcher->query(RegistrationsQuery::class, [(string) $other->getKey()])->count())->toBe(0)
        ->and($dispatcher->query(EventRegistrationStatsQuery::class, $foreign->event_id)->count())->toBe(0)
        ->and($dispatcher->query(EventRegistrationStatsQuery::class, $own->event_id)->count())->toBe(1);
});

it('answers 403 to a bulk approval by a role holding approve-registrations without view-registrations (§5 #3)', function (): void {
    $this->withBrand();
    [, $approver] = registrationTypeOperator(['platform.access-admin', 'registration.approve-registrations']);
    $registration = regConsoleAuthApprovable();

    $this->actingAs($approver)
        ->post('http://admin.regtypes.test/admin/registrations/bulk-approve', ['ids' => [$registration->id]])
        ->assertForbidden();

    expect($registration->refresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('answers 404 to a reduction of an unknown registration for a reader without reduce-registration-quantity (§5 #3)', function (): void {
    $this->withBrand();
    [, $reader] = registrationTypeOperator(['platform.access-admin', 'registration.view-registrations']);

    $this->actingAs($reader)
        ->post('http://admin.regtypes.test/admin/registrations/'.((string) Str::ulid()).'/reduce-quantity', [
            'units' => 1,
            'reasonCode' => 'registrant-request',
        ])
        ->assertNotFound();
});

it('answers a validation error, not 403, to a hand-crafted bulk approval with invalid ids by a reader without approve-registrations (§5 #11)', function (): void {
    $this->withBrand();
    [, $reader] = registrationTypeOperator(['platform.access-admin', 'registration.view-registrations']);

    $this->actingAs($reader)
        ->post('http://admin.regtypes.test/admin/registrations/bulk-approve', ['ids' => ['not-a-ulid']])
        ->assertSessionHasErrors('ids.0');
});

it('answers 404, not 403, to a decision on an unknown entry condition by a reader without verify-entry-conditions (§5 #11)', function (): void {
    $this->withBrand();
    [, $registration] = regConsoleAuthDeclared();
    [, $reader] = registrationTypeOperator(['platform.access-admin', 'registration.view-registrations']);

    $this->actingAs($reader)
        ->post("http://admin.regtypes.test/admin/registrations/{$registration->id}/entry-conditions/".((string) Str::ulid()).'/decide', [
            'state' => 'verified',
        ])
        ->assertNotFound();
});

it('lets a missing approve capability through a bulk approval as 403 and approves nothing', function (): void {
    $this->withBrand();
    [, $reader] = registrationTypeOperator(['platform.access-admin', 'registration.view-registrations']);
    $registration = regConsoleAuthApprovable();

    $this->actingAs($reader)
        ->post('http://admin.regtypes.test/admin/registrations/bulk-approve', ['ids' => [$registration->id]])
        ->assertForbidden();

    expect($registration->refresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('approves the own registration of a bulk selection and skips the one of a brand outside the scope', function (): void {
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.regconsole.test'])->save();
    $mine = Brand::factory()->for($operator)->create(['slug' => 'regconsole-mine']);
    $other = Brand::factory()->for($operator)->create(['slug' => 'regconsole-other']);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'registration.view-registrations', 'registration.approve-registrations']);

    $this->withBrand($other);
    $foreign = regConsoleAuthApprovable();
    $this->withBrand($mine);
    $own = regConsoleAuthApprovable();

    $this->actingAs($user)
        ->post('http://admin.regconsole.test/admin/registrations/bulk-approve', ['ids' => [$own->id, $foreign->id]])
        ->assertRedirect();

    expect($own->refresh()->status)->toBe(RegistrationStatus::Approved)
        ->and($foreign->refresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('skips a registration that vanishes during a bulk approval and approves the rest', function (): void {
    $this->withBrand();
    [, $admin] = registrationTypeOperator(['platform.access-admin', 'registration.view-registrations', 'registration.approve-registrations']);
    $vanishing = regConsoleAuthApprovable();
    $remaining = regConsoleAuthApprovable();

    // The row is gone by the time the Action re-reads it (`refresh()` after
    // the approval event); the transaction rolls its own work back.
    Event::listen(RegistrationApproved::class, function (RegistrationApproved $event) use ($vanishing): void {
        if ($event->registrationId === $vanishing->id) {
            Registration::withoutGlobalScopes()->whereKey($vanishing->id)->forceDelete();
        }
    });

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registrations/bulk-approve', ['ids' => [$vanishing->id, $remaining->id]])
        ->assertRedirect();

    expect($remaining->refresh()->status)->toBe(RegistrationStatus::Approved);
});

it('offers reduce and verify on the list by the capabilities of their Actions (R3)', function (): void {
    $this->withBrand();
    [, $reader] = registrationTypeOperator([
        'platform.access-admin',
        'registration.view-registrations',
        'registration.reduce-registration-quantity',
    ]);

    $this->actingAs($reader)
        ->get('http://admin.regtypes.test/admin/registrations')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canReduceQuantity', true)
            ->where('canVerifyEntryConditions', false));
});

it('shows a registration with its type, its declaration and the decision controls by DecideEntryConditionAssertion (R3)', function (): void {
    $this->withBrand();
    [$condition, $registration] = regConsoleAuthDeclared();
    $typeName = RegistrationType::query()->findOrFail($registration->registration_type_id)->name;
    [, $verifier] = registrationTypeOperator([
        'platform.access-admin',
        'registration.view-registrations',
        'registration.verify-entry-conditions',
    ]);

    $this->actingAs($verifier)
        ->get("http://admin.regtypes.test/admin/registrations/{$registration->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/registrations/Show')
            ->where('registration.typeName', $typeName)
            ->where('canVerifyEntryConditions', true)
            ->has('entryConditions', 1)
            ->where('entryConditions.0.conditionId', $condition->id)
            ->where('entryConditions.0.state', 'asserted')
            ->where('entryConditions.0.stillRequired', true));
});

it('records one export audit row as the downloading person, for a role that may export without viewing', function (): void {
    $this->withBrand();
    [, $exporter] = registrationTypeOperator(['platform.access-admin', 'registration.export-registrations']);
    Registration::factory()->count(2)->create();

    $this->actingAs($exporter)
        ->get('http://admin.regtypes.test/admin/registrations/export')
        ->assertOk();

    $entry = AuditLogEntry::query()->where('action', 'registration.registrations.exported')->sole();

    expect($entry->actor_id)->toBe((string) $exporter->getKey())
        ->and($entry->context['rows'])->toBe(2);
});

it('answers zeros, not 404, for the stats of an event of a brand outside the console scope', function (): void {
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.regconsole.test'])->save();
    $mine = Brand::factory()->for($operator)->create(['slug' => 'regconsole-stats-mine']);
    $other = Brand::factory()->for($operator)->create(['slug' => 'regconsole-stats-other']);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'registration.view-registrations']);

    $this->withBrand($other);
    $type = RegistrationType::factory()->create();
    Registration::factory()->forType($type)->create();

    $this->actingAs($user)
        ->getJson("http://admin.regconsole.test/admin/events/{$type->event_id}/registration-stats")
        ->assertOk()
        ->assertJsonPath('types', [])
        ->assertJsonPath('counts.submitted', 0);
});

it('reads the ticket types of an event through the shared reader: sold units against the tightest quota', function (): void {
    $this->withBrand();
    [$operator, $reader] = registrationTypeOperator(['platform.access-admin', 'registration.view-registrations']);
    $type = RegistrationType::factory()->create();
    $type->quotas()->attach([Quota::factory()->withCapacity(5)->create()->id, Quota::factory()->withCapacity(50)->create()->id]);
    Registration::factory()->forType($type)->quantity(2)->create();
    Registration::factory()->forType($type)->cancelled()->create();
    registrationConsoleSignIn($operator, $reader);

    $rows = app(EventRegistrationStats::class)->ticketTypes(
        app(ActionDispatcher::class)->query(EventRegistrationStatsQuery::class, $type->event_id),
        $type->event_id,
    );

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['id'])->toBe($type->id)
        ->and($rows[0]['sold'])->toBe(2)
        ->and($rows[0]['capacity'])->toBe(5);
});
