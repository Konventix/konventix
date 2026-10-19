<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Registration\Models\Registration;
use Konventix\Resources\Enums\ClaimState;
use Spatie\Permission\PermissionRegistrar;

/**
 * The seat card's capability flags (#482), read through the real console
 * route: the middleware sets the permission team and the gate, so the flags
 * are what an orga user actually sees — not what the slot returns when
 * called with a hand-set team id. Row builders (`seatingClaim`, …) are
 * Resources' tests/Helpers.php, loaded for every worker by tests/Pest.php.
 */

/**
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User}
 */
function seatCardOperatorAdmin(array $permissions): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.seatcard.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Operator Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * A user with the given permissions on the brand team only, granted the way
 * `permissions:sync` materialises them: a brand role plus a `model_has_roles`
 * row.
 *
 * @param  list<string>  $permissions
 */
function seatCardBrandUser(string $brandId, array $permissions): User
{
    $user = User::factory()->create();

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Seat card brand team', 'guard_name' => 'web', 'brand_id' => $brandId]);
    $role->givePermissionTo($permissions);

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $brandId,
    ]);

    return $user;
}

/**
 * @return array{canMove: bool, canPlace: bool, canRelease: bool}
 */
function seatCardFlags(object $test, User $viewer, Registration $registration): array
{
    $flags = [];

    $test->actingAs($viewer)
        ->get("http://admin.seatcard.test/admin/registrations/{$registration->getKey()}")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$flags): void {
            $slots = $page->toArray()['props']['slots'];

            expect($slots)->toHaveCount(1)
                ->and($slots[0]['component'])->toBe('resources/RegistrationSeatCard');

            $card = $slots[0]['props']['card'];
            $flags = ['canMove' => $card['canMove'], 'canPlace' => $card['canPlace'], 'canRelease' => $card['canRelease']];
        });

    return $flags;
}

function seatCardScene(): Registration
{
    $registration = Registration::factory()->confirmed()->create();
    $type = seatingCategory($registration->event_id);
    seatingClaim($registration->event_id, $registration->getKey(), (string) $registration->registrant_user_id, [$type->getKey()], 1, ClaimState::Unplaced);

    return $registration;
}

it('lets the card carry move, place and release for an operator admin holding the seat capabilities', function (): void {
    [$operator, $admin] = seatCardOperatorAdmin([
        'platform.access-admin',
        'registration.view-registrations',
        'resources.view-resources',
        'resources.book-on-behalf',
        'resources.release-bookings',
    ]);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'SXLan']));
    $this->activateModule('resources', $brand);
    $registration = seatCardScene();

    expect(seatCardFlags($this, $admin, $registration))->toBe(['canMove' => true, 'canPlace' => true, 'canRelease' => true]);
});

it('lets the card carry all flags as false without the seat capabilities', function (): void {
    [$operator, $admin] = seatCardOperatorAdmin(['platform.access-admin', 'registration.view-registrations']);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'SXLan']));
    $this->activateModule('resources', $brand);
    $registration = seatCardScene();

    expect(seatCardFlags($this, $admin, $registration))->toBe(['canMove' => false, 'canPlace' => false, 'canRelease' => false]);
});

it('lets a brand-team user place and move but not release without the release capability', function (): void {
    [$operator] = seatCardOperatorAdmin(['platform.access-admin']);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'SXLan']));
    $this->activateModule('resources', $brand);
    $registration = seatCardScene();
    $user = seatCardBrandUser($registration->brand_id, [
        'platform.access-admin',
        'registration.view-registrations',
        'resources.view-resources',
        'resources.book-on-behalf',
    ]);

    expect(seatCardFlags($this, $user, $registration))->toBe(['canMove' => true, 'canPlace' => true, 'canRelease' => false]);
});

it('offers no button to a role holding the seat capabilities without view-resources, whose endpoints would answer 403 (M2)', function (): void {
    [$operator, $admin] = seatCardOperatorAdmin([
        'platform.access-admin',
        'registration.view-registrations',
        'resources.book-on-behalf',
        'resources.release-bookings',
    ]);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'SXLan']));
    $this->activateModule('resources', $brand);
    $registration = seatCardScene();

    expect(seatCardFlags($this, $admin, $registration))->toBe(['canMove' => false, 'canPlace' => false, 'canRelease' => false]);
});
