<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionHolderAssigned;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Event\Events\EventCreated;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Registration\Data\RegistrationMailData;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\Permission as RegistrationPermission;
use Konventix\Registration\Models\Registration;
use Spatie\Permission\PermissionRegistrar;

/**
 * Helpers that more than one file of this module's suite calls. Pest loads
 * every module's tests/Helpers.php from tests/Pest.php, so they exist in
 * every worker of a parallel run — a function declared inside a *Test.php
 * file exists only in the process that happened to load that file, and the
 * names stay process-global across all modules (.ai/rules/tests.md).
 */
function emptySubmission(): SubmitRegistrationData
{
    return new SubmitRegistrationData(
        organizationName: null,
        billingRecipientName: null,
        billingEmail: null,
    );
}

/**
 * A submission that buys `$quantity` units (Task 19). Lives here rather than
 * in a test file because more than one file calls it (.ai/rules/tests.md).
 */
function quantitySubmission(int $quantity): SubmitRegistrationData
{
    return new SubmitRegistrationData(
        organizationName: null,
        billingRecipientName: null,
        billingEmail: null,
        quantity: $quantity,
    );
}

/**
 * A submission that declares the given entry conditions (ADR-0066 §6.2).
 * Lives here rather than in a test file because more than one file calls it
 * (.ai/rules/tests.md).
 *
 * @param  list<string>  $conditionIds
 */
function entryConditionSubmission(array $conditionIds, int $quantity = 1): SubmitRegistrationData
{
    return new SubmitRegistrationData(
        organizationName: null,
        billingRecipientName: null,
        billingEmail: null,
        quantity: $quantity,
        acceptedEntryConditionIds: $conditionIds,
        acceptedLegalTexts: true,
    );
}

function regMailsRender(string $templateKey, RegistrationMailData $payload, string $locale = 'de'): string
{
    $message = new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: (string) Str::ulid(),
        recipientId: (string) Str::ulid(),
        recipientEmail: 'registrant@example.test',
        recipientLocale: $locale,
        templateKey: $templateKey,
        payload: $payload,
        channel: Channel::Mail->value,
    );

    return app(TemplateRenderer::class)->render($message)->body;
}

/**
 * ADR-0029: the registration-type and quota console — the offer (ADR-0005),
 * its price declaration (ADR-0017) and the quotas it draws on.
 *
 * Helper name prefixed with the module: Pest helpers are process-global
 * across every module's test files (.ai/rules/tests.md).
 */
function registrationTypeOperator(array $permissions = [
    'platform.access-admin',
    'registration.manage-registration-types',
    'registration.manage-quotas',
]): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.regtypes.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Operator Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * Takes the brand rather than creating it: a plain Pest helper runs in global
 * scope and cannot call the protected `withBrand()` on the TestCase
 * (.ai/rules/tests.md).
 */
function registrationTypeEvent(Brand $brand, string $name = 'SXLan 2027'): string
{
    $eventId = (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId,
        brandId: $brand->id,
        slug: 'sxlan-2027',
        name: $name,
        startsAt: '2027-05-14 18:00:00',
        endsAt: '2027-05-16 14:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));

    return $eventId;
}

/**
 * Dispatches `$action` as a signed-in person who holds no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, the
 * audited `authorization.denied` row carrying the Action's class and
 * capability with the person as actor, and the `authorization.denied`
 * WARNING log record (the log is spied from the start of this helper). For
 * a participant Action (`platform.authenticated`) the person passes the
 * capability and is refused by the row rule — the same three records.
 */
function registrationAssertDenied(string $action, mixed ...$arguments): void
{
    Log::spy();

    $user = User::factory()->create();
    test()->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments))->toThrow(AuthorizationDenied::class);

    $audit = DB::table('audit_log_entries')
        ->where('action', 'authorization.denied')
        ->where('actor_id', (string) $user->getKey())
        ->get()
        ->first(fn (object $row): bool => (json_decode((string) $row->context, true)['action'] ?? null) === $action);

    expect($audit)->not->toBeNull()
        ->and($audit->actor_type)->toBe('user')
        ->and(json_decode((string) $audit->context, true)['capability'])->toBe($action::capability()->value);

    assertAuthorizationDeniedLogged($action);
}

/**
 * The operator that owns `$brand`, given an admin host and a user holding
 * the given capabilities on it, granted the way `permissions:sync`
 * materialises them — `staffingConsoleOperator()`'s shape, with every
 * Registration capability as the default. The host is distinct from every
 * other test's: `operators.admin_host` is unique.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function registrationConsoleOperator(Brand $brand, ?array $permissions = null, ?Operator $operator = null, string $host = 'admin.registration.test'): array
{
    $permissions ??= ['platform.access-admin', ...array_map(static fn (RegistrationPermission $case): string => $case->value, RegistrationPermission::cases())];

    $operator ??= Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Registration Console '.Str::lower(Str::random(6)),
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * What the console middleware does for a request, for tests that dispatch
 * without going through HTTP (ADR-0015): the permission team (the
 * operator's, or the active brand's for a brand user), the person signed
 * in, the console scope resolved and — for a brand user — activated on
 * `$activeBrandId`. Pass `$resolveScope: false` for a request that never
 * resolved one; `$activeBrandId` activates the brand of a brand user. The
 * one definition for every Registration task (Tasks 2–5 call it).
 *
 * Prefixed with the module: Pest helpers are process-global (.ai/rules/tests.md).
 */
function registrationConsoleSignIn(Operator $operator, User $user, ?string $activeBrandId = null, bool $resolveScope = true): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($activeBrandId ?? $operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($user->fresh());

    if ($resolveScope) {
        $scope = app(ConsoleScope::class);
        $scope->resolve($operator, $user);

        if ($activeBrandId !== null) {
            $scope->activate($activeBrandId);
        }
    }
}

/**
 * Issues one live ticket for a registration the way Admission announces it
 * (#682): `AdmissionIssued`, and `AdmissionHolderAssigned` when somebody is
 * named. The read model `registration_held_tickets` is filled by its own
 * listener, so "who is coming" is exercised end to end. Returns the
 * admission's ULID.
 */
function registrationIssueTicket(Registration $registration, ?string $holderUserId = null): string
{
    $admissionId = (string) Str::ulid();

    event(new AdmissionIssued(
        admissionId: $admissionId,
        registrationId: (string) $registration->getKey(),
        eventId: (string) $registration->event_id,
        brandId: (string) $registration->brand_id,
        role: 'visitor',
        holderUserId: null,
        issuedAt: now()->toIso8601String(),
        buyerUserId: (string) $registration->registrant_user_id,
    ));

    if ($holderUserId !== null) {
        event(new AdmissionHolderAssigned(
            admissionId: $admissionId,
            registrationId: (string) $registration->getKey(),
            eventId: (string) $registration->event_id,
            brandId: (string) $registration->brand_id,
            holderUserId: $holderUserId,
            viaClaimLink: false,
            assignedAt: now()->toIso8601String(),
        ));
    }

    return $admissionId;
}

/**
 * The common case: the buyer holds the registration's one ticket, or
 * `holderUserId: false` leaves it unassigned. Returns the registration.
 */
function registrationHeldTicket(Registration $registration, string|false|null $holderUserId = null): Registration
{
    registrationIssueTicket($registration, $holderUserId === false ? null : ($holderUserId ?? (string) $registration->registrant_user_id));

    return $registration;
}

/** The ticket ends (cancellation, refund, quantity reduction, crew release all emit this). */
function registrationRevokeTicket(Registration $registration, string $admissionId): void
{
    event(new AdmissionRevoked(
        admissionId: $admissionId,
        registrationId: (string) $registration->getKey(),
        eventId: (string) $registration->event_id,
        brandId: (string) $registration->brand_id,
        revokedByUserId: null,
        reasonCode: 'registration_cancelled',
        revokedAt: now()->toIso8601String(),
    ));
}
