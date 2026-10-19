<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Actions\ArchiveEntryCondition;
use Konventix\Registration\Actions\CreateEntryCondition;
use Konventix\Registration\Actions\CreateQuota;
use Konventix\Registration\Actions\CreateRegistrationType;
use Konventix\Registration\Actions\DeleteUnusedRegistrationType;
use Konventix\Registration\Actions\LinkQuotaToTypes;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Actions\UpdateEntryCondition;
use Konventix\Registration\Actions\UpdateQuota;
use Konventix\Registration\Actions\UpdateRegistrationType;
use Konventix\Registration\Data\EntryConditionData;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\QuotaData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\EntryConditionVerification;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\ApiEventQuery;
use Konventix\Registration\Queries\ApiImportEventQuery;
use Konventix\Registration\Queries\ApiQuotaQuery;
use Konventix\Registration\Queries\ApiRegistrationTypeQuery;
use Konventix\Registration\Queries\EntryConditionQuery;
use Konventix\Registration\Queries\EntryConditionsQuery;
use Konventix\Registration\Queries\QuotaQuery;
use Konventix\Registration\Queries\QuotasAdminQuery;
use Konventix\Registration\Queries\RegistrationTypeQuery;
use Konventix\Registration\Queries\RegistrationTypesAdminQuery;

/**
 * ADR-0015 for the offer catalogue consoles (addendum §2.2, §2.3, Task 4b):
 * types, entry conditions, quotas. One denial per Action (audited, logged,
 * nothing written), one allow per Action through the dispatcher inside a
 * resolved console scope, the console-brand row rule on the create Actions
 * and on a foreign row, the six Queries' capability and narrowing, and the
 * fixed declaration count on the condition editor. The pages stay pinned by
 * RegistrationTypeAdminTest, EntryConditionCrudTest and the API tests.
 *
 * Helpers prefixed `regCatalogue`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function regCatalogueConditionData(string $key = 'student'): EntryConditionData
{
    return new EntryConditionData(
        id: null,
        eventId: null,
        key: $key,
        name: 'Student ticket',
        description: null,
        assertionText: 'I am enrolled as a student.',
        documentHint: 'Student ID',
        verification: EntryConditionVerification::DocumentAtDoor,
    );
}

function regCatalogueTypeData(string $eventId, string $name = 'Day ticket'): RegistrationTypeData
{
    return new RegistrationTypeData(
        eventId: $eventId,
        name: $name,
        visibility: RegistrationVisibility::Public,
        approval: RegistrationApproval::None,
        settlement: RegistrationSettlement::Free,
        confirmationGate: ConfirmationGate::OnSubmit,
        termsDays: 14,
        grants: [new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)],
    );
}

function regCatalogueManagers(): array
{
    return registrationTypeOperator([
        'platform.access-admin',
        'registration.manage-registration-types',
        'registration.manage-quotas',
        'registration.manage-entry-conditions',
    ]);
}

it('refuses each catalogue Action without its capability, audited and logged, and writes nothing', function (): void {
    $brand = $this->withBrand();
    $condition = EntryCondition::factory()->create();
    $quota = Quota::factory()->withCapacity(5)->create();
    $type = RegistrationType::factory()->create();
    $unused = RegistrationType::factory()->create();

    foreach ([
        [CreateEntryCondition::class, [(string) $brand->getKey(), regCatalogueConditionData('denied')]],
        [UpdateEntryCondition::class, [$condition, regCatalogueConditionData('renamed')]],
        [ArchiveEntryCondition::class, [$condition]],
        [CreateQuota::class, [(string) $brand->getKey(), new QuotaData(name: 'Denied', capacity: 1)]],
        [UpdateQuota::class, [$quota, new QuotaData(name: 'Denied', capacity: 9)]],
        [LinkQuotaToTypes::class, [$quota, [$type->id]]],
        [CreateRegistrationType::class, [(string) $brand->getKey(), regCatalogueTypeData($type->event_id, 'Denied')]],
        [UpdateRegistrationType::class, [$type, regCatalogueTypeData($type->event_id, 'Denied')]],
        [DeleteUnusedRegistrationType::class, [$unused]],
    ] as [$action, $arguments]) {
        registrationAssertDenied($action, ...$arguments);
    }

    expect(EntryCondition::withoutBrandScope()->count())->toBe(1)
        ->and($condition->refresh()->archived_at)->toBeNull()
        ->and($quota->refresh()->capacity)->toBe(5)
        ->and($quota->registrationTypes()->count())->toBe(0)
        ->and(RegistrationType::withoutBrandScope()->where('name', 'Denied')->exists())->toBeFalse()
        ->and($unused->fresh())->not->toBeNull();
});

it('runs each catalogue Action through the dispatcher for a holder of its capability in the console scope', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = regCatalogueManagers();
    $eventId = registrationTypeEvent($brand);
    $unused = RegistrationType::factory()->forEvent($eventId)->create();
    registrationConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);
    $brandId = (string) $brand->getKey();

    $condition = $dispatcher->dispatch(CreateEntryCondition::class, $brandId, regCatalogueConditionData());
    $dispatcher->dispatch(UpdateEntryCondition::class, $condition, regCatalogueConditionData('student-ticket'));
    $dispatcher->dispatch(ArchiveEntryCondition::class, $condition->refresh());
    $quota = $dispatcher->dispatch(CreateQuota::class, $brandId, new QuotaData(name: 'Hall', capacity: 100));
    $dispatcher->dispatch(UpdateQuota::class, $quota, new QuotaData(name: 'Hall', capacity: 120));
    $type = $dispatcher->dispatch(CreateRegistrationType::class, $brandId, regCatalogueTypeData($eventId));
    // Update before link: `UpdateRegistrationType` syncs the type's quotas to
    // its data's `quotaIds` (empty here), which would detach a link made first.
    $dispatcher->dispatch(UpdateRegistrationType::class, $type->refresh(), regCatalogueTypeData($eventId, 'Weekend ticket'));
    $dispatcher->dispatch(LinkQuotaToTypes::class, $quota->refresh(), [$type->id]);
    $dispatcher->dispatch(DeleteUnusedRegistrationType::class, $unused);

    expect($condition->refresh()->key)->toBe('student-ticket')
        ->and($condition->archived_at)->not->toBeNull()
        ->and($quota->refresh()->capacity)->toBe(120)
        ->and($type->refresh()->name)->toBe('Weekend ticket')
        ->and($quota->registrationTypes()->pluck('registration_types.id')->all())->toBe([$type->id])
        ->and($unused->fresh())->toBeNull();
});

it('refuses a create Action for a brand outside the console scope and allows the own brand', function (): void {
    $mine = $this->withBrand();
    $other = Brand::factory()->create(['slug' => 'reg-catalogue-other']);
    $eventId = registrationTypeEvent($mine);
    $user = brandConsoleUser($mine, [
        'platform.access-admin',
        'registration.manage-registration-types',
        'registration.manage-quotas',
        'registration.manage-entry-conditions',
    ]);
    registrationConsoleSignIn(instanceOperator(), $user, (string) $mine->getKey());
    $dispatcher = app(ActionDispatcher::class);

    foreach ([
        [CreateEntryCondition::class, regCatalogueConditionData('scope-check')],
        [CreateQuota::class, new QuotaData(name: 'Scope check', capacity: 1)],
        [CreateRegistrationType::class, regCatalogueTypeData($eventId, 'Scope check')],
    ] as [$action, $data]) {
        expect(fn () => $dispatcher->dispatch($action, (string) $other->getKey(), $data))->toThrow(AuthorizationDenied::class);

        $created = $dispatcher->dispatch($action, (string) $mine->getKey(), $data);

        expect($created->brand_id)->toBe((string) $mine->getKey());
    }
});

it('answers 404 for a catalogue write on a row of a brand outside the console scope', function (): void {
    $mine = $this->withBrand();
    $other = Brand::factory()->create(['slug' => 'reg-catalogue-foreign']);
    $this->withBrand($other);
    $foreign = Quota::factory()->withCapacity(5)->create();
    $this->withBrand($mine);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'registration.manage-quotas']);
    registrationConsoleSignIn(instanceOperator(), $user, (string) $mine->getKey());

    expect(fn () => app(ActionDispatcher::class)->dispatch(UpdateQuota::class, $foreign, new QuotaData(name: 'Leak', capacity: 9)))
        ->toThrow(ModelNotFoundException::class);

    expect($foreign->refresh()->capacity)->toBe(5);
});

it('refuses a catalogue Query without its capability, logged', function (string $query): void {
    Log::spy();
    $this->withBrand();
    [$operator, $reader] = registrationTypeOperator(['platform.access-admin', 'registration.view-registrations']);
    registrationConsoleSignIn($operator, $reader);

    expect(fn () => app(ActionDispatcher::class)->query($query, []))->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged($query);
})->with([
    RegistrationTypesAdminQuery::class,
    RegistrationTypeQuery::class,
    EntryConditionsQuery::class,
    EntryConditionQuery::class,
    QuotasAdminQuery::class,
    QuotaQuery::class,
]);

it('narrows the catalogue Queries to the console scope whatever brands the caller names', function (string $query): void {
    $mine = $this->withBrand();
    RegistrationType::factory()->create();
    EntryCondition::factory()->create();
    Quota::factory()->create();
    $other = Brand::factory()->create(['slug' => 'reg-catalogue-narrow']);
    $this->withBrand($other);
    RegistrationType::factory()->create();
    EntryCondition::factory()->create();
    Quota::factory()->create();
    $this->withBrand($mine);
    $user = brandConsoleUser($mine, [
        'platform.access-admin',
        'registration.manage-registration-types',
        'registration.manage-quotas',
        'registration.manage-entry-conditions',
    ]);
    registrationConsoleSignIn(instanceOperator(), $user, (string) $mine->getKey());
    $dispatcher = app(ActionDispatcher::class);

    // `get()`, not `count()`: the type list orders by a correlated
    // subselect, and Postgres refuses an ORDER BY beside a bare aggregate.
    expect($dispatcher->query($query, [(string) $mine->getKey(), (string) $other->getKey()])->get())->toHaveCount(1)
        ->and($dispatcher->query($query, [(string) $other->getKey()])->get())->toHaveCount(0);
})->with([
    RegistrationTypesAdminQuery::class,
    RegistrationTypeQuery::class,
    EntryConditionsQuery::class,
    EntryConditionQuery::class,
    QuotasAdminQuery::class,
    QuotaQuery::class,
]);

it('counts the declarations resting on a condition on its editor', function (): void {
    $this->withBrand();
    $condition = EntryCondition::factory()->student()->create();
    $type = RegistrationType::factory()->create();
    $type->entryConditions()->attach($condition->id, ['position' => 0]);
    app(SubmitRegistration::class)->handle($type, (string) User::factory()->create()->getKey(), entryConditionSubmission([$condition->id]));
    [, $admin] = registrationTypeOperator(['platform.access-admin', 'registration.manage-entry-conditions']);

    $this->actingAs($admin)
        ->get("http://admin.regtypes.test/admin/entry-conditions/{$condition->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('condition.assertions', 1)
            ->has('types', 1)
            ->where('types.0.id', $type->id));
});

it('lists a quota with the names of the types drawing on it, by name', function (): void {
    $this->withBrand();
    $quota = Quota::factory()->withCapacity(10)->create();
    $quota->registrationTypes()->attach([
        RegistrationType::factory()->create(['name' => 'Zeta pass'])->id,
        RegistrationType::factory()->create(['name' => 'Alpha pass'])->id,
    ]);
    [, $admin] = registrationTypeOperator(['platform.access-admin', 'registration.manage-quotas']);

    $this->actingAs($admin)
        ->get('http://admin.regtypes.test/admin/quotas')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('quotas.data', 1)
            ->where('quotas.data.0.typeNames', ['Alpha pass', 'Zeta pass']));
});

it('refuses the catalogue writes with 403 before looking the row up, for a reader without the capability', function (): void {
    $this->withBrand();
    [, $reader] = registrationTypeOperator(['platform.access-admin', 'registration.view-registrations']);
    $unknown = (string) Str::ulid();

    $this->actingAs($reader)->put("http://admin.regtypes.test/admin/quotas/{$unknown}", ['name' => 'Q', 'capacity' => 1])->assertForbidden();
    $this->actingAs($reader)->put("http://admin.regtypes.test/admin/registration-types/{$unknown}", [])->assertForbidden();
    $this->actingAs($reader)->post("http://admin.regtypes.test/admin/entry-conditions/{$unknown}/archive")->assertForbidden();
});

it('orders the type list by a direction it knows and falls back for one it does not', function (): void {
    $mine = $this->withBrand();
    RegistrationType::factory()->create(['name' => 'Beta']);
    RegistrationType::factory()->create(['name' => 'Alpha']);
    [$operator, $admin] = registrationTypeOperator(['platform.access-admin', 'registration.manage-registration-types']);
    registrationConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);
    $names = fn (array $sort): array => $dispatcher
        ->query(RegistrationTypesAdminQuery::class, [(string) $mine->getKey()], null, null, $sort)
        ->get()
        ->pluck('name')
        ->all();

    expect($names(['column' => 'name', 'direction' => 'sideways']))->toBe(['Alpha', 'Beta'])
        ->and($names(['column' => 'name', 'direction' => 'DESC']))->toBe(['Beta', 'Alpha'])
        ->and($names(['column' => 'name']))->toBe(['Alpha', 'Beta'])
        ->and($names(['column' => 'nonsense', 'direction' => 'asc']))->toHaveCount(2);
});

it('refuses a non-string key for the token API Queries instead of reading it as an empty key', function (string $query): void {
    $this->withBrand();
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('registration:test'));

    expect(fn () => $dispatcher->query($query, 12345))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $dispatcher->query($query))->toThrow(InvalidArgumentException::class)
        // A string of no accepted shape still matches nothing (the controller's 404).
        ->and($dispatcher->query($query, 'not-a-key')->get())->toHaveCount(0);
})->with([
    ApiEventQuery::class,
    ApiImportEventQuery::class,
    ApiQuotaQuery::class,
    ApiRegistrationTypeQuery::class,
]);
