<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JsonSchema\Constraints\Factory;
use JsonSchema\SchemaStorage;
use JsonSchema\Validator;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * Shared fixtures for the event admin console tests (ADR-0029). Every
 * function here is process-global and loaded for every worker from
 * `tests/Pest.php` (.ai/rules/tests.md): a helper a second test file calls
 * cannot live inside a `*Test.php`, because under `--parallel` the worker
 * running that second file never loads the first. Prefixed `eventsAdmin`
 * to stay apart from Venue's `venuesAdmin*` and every other module's
 * Helpers.php.
 */

/**
 * An operator with an admin host and a user holding the given
 * capabilities on it, granted the way `permissions:sync` materialises
 * them (a role scoped to the operator plus the assignment). The host is
 * fixed — `operators.admin_host` is unique, so a test needs exactly one.
 *
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User}
 */
function eventsAdminOperator(array $permissions = ['platform.access-admin', 'event.view-events']): array
{
    // The instance runs as one operator (ADR-0001): reuse the one the test's
    // default brand already belongs to, so that brand is inside its console scope.
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.eventsadmin.test'])->save();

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
 * An admin allowed to `event.update-event`, a brand-owned event, and the
 * `PUT /admin/events/{event}` payload that saves it unchanged — a test
 * spreads its own field on top. Sets the ambient brand for the caller.
 *
 * @return array{0: User, 1: Event, 2: array<string, mixed>}
 */
function eventsAdminEditable(): array
{
    [$operator, $admin] = eventsAdminOperator(['platform.access-admin', 'event.view-events', 'event.view-venues', 'event.update-event']);

    // The operator's own brand: the dispatcher refuses rows outside the console scope.
    test()->withBrand(Brand::factory()->for($operator)->create());
    $event = Event::factory()->create([
        'starts_at' => '2027-06-15 10:00:00',
        'ends_at' => '2027-06-16 18:00:00',
    ]);

    $payload = [
        'name' => $event->name,
        'slug' => $event->slug,
        'description' => $event->description,
        'startsAt' => $event->starts_at->format('Y-m-d H:i:s'),
        'endsAt' => $event->ends_at->format('Y-m-d H:i:s'),
        'timezone' => $event->timezone,
        'visibility' => $event->visibility->value,
        'reentryPolicy' => $event->reentry_policy->value,
    ];

    return [$admin, $event, $payload];
}

/**
 * Dispatches `$action` as a signed-in person who holds no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, the
 * audited `authorization.denied` row carrying the Action's class and
 * capability with the person as actor, and the `authorization.denied`
 * WARNING log record (the log is spied from the start of this helper). For
 * an inner Action (`platform.authenticated` + `SystemOnly`) the person passes
 * the capability and is refused by the row rule: the same three records.
 */
function eventAssertDenied(string $action, mixed ...$arguments): void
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
 * What the console middleware does for a request, for tests that dispatch
 * without going through HTTP (ADR-0015): the permission team (the operator's,
 * or the active brand's for a brand user), the person signed in, the console
 * scope resolved and, for a brand user, activated on `$activeBrandId`.
 * Prefixed with the module: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function eventConsoleSignIn(Operator $operator, User $user, ?string $activeBrandId = null): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($activeBrandId ?? $operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($user->fresh());

    $scope = app(ConsoleScope::class);
    $scope->resolve($operator, $user);

    if ($activeBrandId !== null) {
        $scope->activate($activeBrandId);
    }
}

/**
 * Validates a LAN Party Publishing document (JSON text) against the vendored
 * v2 schema (#757), the contract the endpoint is held to. The schema is
 * registered under its own `$id`, so its internal `#/definitions/...`
 * references resolve from the fixture and nothing is fetched. Returns the
 * validator's messages, empty for a valid document.
 *
 * @return list<string>
 */
function lppsSchemaErrors(string $json): array
{
    $schema = json_decode((string) file_get_contents(__DIR__.'/Fixtures/lan-party-publishing-standard-v2.schema'));

    $storage = new SchemaStorage;
    $storage->addSchema($schema->{'$id'}, $schema);

    $validator = new Validator(new Factory($storage));
    $document = json_decode($json);
    $validator->validate($document, $schema);

    return array_map(
        fn (array $error): string => $error['property'].': '.$error['message'],
        $validator->getErrors(),
    );
}

/**
 * Every object key anywhere in a decoded document, for the "nothing but the
 * standard's own fields" check (#757).
 *
 * @return list<string>
 */
function lppsKeysOf(mixed $node): array
{
    $keys = [];

    if (is_array($node)) {
        foreach ($node as $key => $value) {
            if (is_string($key)) {
                $keys[] = $key;
            }

            $keys = [...$keys, ...lppsKeysOf($value)];
        }
    }

    return array_values(array_unique($keys));
}

/**
 * A second signed-in person on the same operator as `eventsAdminOperator()`,
 * holding only the given capabilities, for the "may not" half of a test that
 * already made its admin (the helper's role name is unique per operator).
 *
 * @param  list<string>  $permissions
 */
function eventsAdminOther(array $permissions): User
{
    $operator = instanceOperator();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Limited Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $user = User::factory()->create();
    $user->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $user;
}
