<?php

declare(strict_types=1);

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
 * The console's registration page carries the `registration.admin.show` slot
 * (#279): resolved with the registration's own brand in context, because the
 * admin host resolves none and the module gate needs one. Row builders
 * (`seatingClaim`, …) are Resources' tests/Helpers.php, loaded for every
 * worker by tests/Pest.php.
 */
/**
 * @return array{0: Operator, 1: User}
 */
function adminSlotOperator(): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.regslot.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    $permissions = ['platform.access-admin', 'registration.view-registrations'];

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

function adminSlotComponents(AssertableInertia $page): array
{
    return collect($page->toArray()['props']['slots'])->pluck('component')->all();
}

it('carries the Resources contribution when the module is active for the registrations brand', function (): void {
    [$operator, $admin] = adminSlotOperator();
    $brand = $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'SXLan']));
    $this->activateModule('resources', $brand);
    $registration = Registration::factory()->confirmed()->create();
    $type = seatingCategory($registration->event_id);
    seatingClaim($registration->event_id, $registration->getKey(), (string) $registration->registrant_user_id, [$type->getKey()], 1, ClaimState::Unplaced);

    $this->actingAs($admin)
        ->get("http://admin.regslot.test/admin/registrations/{$registration->getKey()}")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            expect(adminSlotComponents($page))->toBe(['resources/RegistrationSeatCard'])
                ->and($page->toArray()['props']['slots'][0]['module'])->toBe('resources')
                ->and($page->toArray()['props']['slots'][0]['props']['card']['claims'][0]['claimState'])->toBe('unplaced');
        });
});

it('carries no contribution when the module is inactive for the registrations brand', function (): void {
    [$operator, $admin] = adminSlotOperator();
    $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'SXLan']));
    $registration = Registration::factory()->confirmed()->create();

    $this->actingAs($admin)
        ->get("http://admin.regslot.test/admin/registrations/{$registration->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('slots', []));
});
