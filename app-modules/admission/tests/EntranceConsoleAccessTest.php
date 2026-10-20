<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Permissions\MaterializeDefaultRoles;

/**
 * The Einlass page's front door (entrance PWA design §4 intro, §5.8): one
 * URL that opens on the first tab the user may see, 403 for a user who may
 * see none, 404 for an event outside their scope.
 */
it('redirects to the Devices tab for a user holding only manage-checkpoints', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.manage-checkpoints']);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId))
        ->assertRedirect(entranceConsoleUrl($operator, $eventId, 'devices'));
});

it('is 403 for a console account holding none of the tab capabilities', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin']);

    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $eventId))->assertForbidden();
});

it('is 404 for another operator\'s event and for an event Admission has no summary of', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)->get(entranceConsoleUrl($operator, (string) Str::ulid()))->assertNotFound();

    $stranger = Operator::factory()->create();
    [$strangerOperator, $strangerAdmin] = entranceConsole($brand, operator: $stranger, host: 'admin.elsewhere.test');

    $this->actingAs($strangerAdmin)->get(entranceConsoleUrl($strangerOperator, $eventId))->assertNotFound();
});

it('gives the Einlass default role the checkpoint and log capabilities and keeps Entrance Staff\'s log access', function (): void {
    $brand = $this->withBrand(ticketOperatorBrand());
    app(MaterializeDefaultRoles::class)->handle($brand, 'admission');

    $desk = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'admission.entrance-desk')->firstOrFail();
    $staff = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'admission.entrance-staff')->firstOrFail();

    // Derivation: the desk held check-in-attendees only; it gains the two
    // capabilities of §5.8. Entrance Staff keeps view-check-in-log and does
    // not get manage-checkpoints.
    expect($desk->hasPermissionTo('admission.check-in-attendees'))->toBeTrue()
        ->and($desk->hasPermissionTo('admission.manage-checkpoints'))->toBeTrue()
        ->and($desk->hasPermissionTo('admission.view-check-in-log'))->toBeTrue()
        ->and($staff->hasPermissionTo('admission.view-check-in-log'))->toBeTrue()
        ->and($staff->hasPermissionTo('admission.manage-checkpoints'))->toBeFalse();
});

it('renames an untouched Einlass role to Entrance Desk in place and leaves a customized one alone (#370)', function (): void {
    $brand = $this->withBrand(ticketOperatorBrand());
    app(MaterializeDefaultRoles::class)->handle($brand, 'admission');

    $desk = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'admission.entrance-desk')->firstOrFail();
    $permissions = $desk->permissions()->pluck('name')->sort()->values()->all();
    expect($desk->name)->toBe('Entrance Desk');

    // A brand materialised before the rename still holds the German name.
    $desk->forceFill(['name' => 'Einlass'])->save();
    app(MaterializeDefaultRoles::class)->handle($brand, 'admission');

    $renamed = $desk->fresh();
    expect($renamed->name)->toBe('Entrance Desk')
        ->and($renamed->getKey())->toBe($desk->getKey())
        ->and($renamed->permissions()->pluck('name')->sort()->values()->all())->toBe($permissions);

    // An operator's edit wins over the default.
    $renamed->forceFill(['name' => 'Einlass', 'customized_at' => now()])->save();
    app(MaterializeDefaultRoles::class)->handle($brand, 'admission');

    expect($desk->fresh()->name)->toBe('Einlass');
});
