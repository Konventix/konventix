<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Resources\Actions\AssignPlacesToRegistration;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\ReleaseSeatForOperator;
use Konventix\Resources\Actions\TransferResourceBooking;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Support\OnBehalfCapability;
use Spatie\Permission\PermissionRegistrar;

it('accepts a holder on the brand team', function (): void {
    $this->withBrand();
    $brand = app(BrandContext::class)->currentOrFail();
    $user = seatingUserWithBookOnBehalf($brand->id);

    expect(app(OnBehalfCapability::class)->holds($brand->id, $user->id, Permission::BookOnBehalf))->toBeTrue();
});

it('accepts a holder on the operator team of the brand', function (): void {
    $this->withBrand();
    $brand = app(BrandContext::class)->currentOrFail();
    [$operator, $admin] = seatingOperator();
    $brand->forceFill(['operator_id' => $operator->getKey()])->save();

    expect(app(OnBehalfCapability::class)->holds($brand->id, $admin->id, Permission::BookOnBehalf))->toBeTrue();
});

it('refuses a user without the capability on either team', function (): void {
    $this->withBrand();
    $brand = app(BrandContext::class)->currentOrFail();

    expect(app(OnBehalfCapability::class)->holds($brand->id, (string) Str::ulid(), Permission::BookOnBehalf))->toBeFalse();
});

it('lets an operator-team admin place a claim through the pick path', function (): void {
    $this->withBrand();
    $brand = app(BrandContext::class)->currentOrFail();
    [$operator, $admin] = seatingOperator();
    $brand->forceFill(['operator_id' => $operator->getKey()])->save();

    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId, ['published_at' => now()]);
    $a = seatingPlace($type->id, 'A-01');
    seatingSave($plan, seatingDocument([$a]));
    seatingWindow($eventId);
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id]);

    app(AssignPlacesToRegistration::class)->handle($claim, [$a['id']], AssignPlacesToRegistration::ACTOR_OPERATOR, $admin->id);

    expect($claim->fresh()->state)->toBe(ClaimState::Placed);
});

it('refuses an admin of another operator even holding the capability on that operator\'s team', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$operatorA] = seatingOperator();
    $brand->forceFill(['operator_id' => $operatorA->getKey()])->save();

    // Operator B holds both seat capabilities on its own team, but the
    // brand belongs to operator A.
    $operatorB = Operator::factory()->create();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operatorB->getKey());
    $names = [Permission::BookOnBehalf->value, Permission::ReleaseBookings->value];

    foreach ($names as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Operator B Admin', 'guard_name' => 'web', 'brand_id' => $operatorB->getKey()]);
    $role->givePermissionTo($names);
    $adminB = User::factory()->create();
    $adminB->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    $capability = app(OnBehalfCapability::class);

    expect($capability->holds($brand->id, $adminB->id, Permission::BookOnBehalf))->toBeFalse()
        ->and($capability->holds($brand->id, $adminB->id, Permission::ReleaseBookings))->toBeFalse();

    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId, ['published_at' => now()]);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1, ClaimState::Placed);
    $booking = seatingBooking($a1, seatingWindow($eventId), $registrationId, $claim);

    expect(fn () => app(TransferResourceBooking::class)->handle($booking, $b3, $adminB->id))->toThrow(AuthorizationException::class)
        ->and(fn () => app(PlaceClaimForOperator::class)->handle($claim, new OperatorPlacementData([['admissionId' => null, 'placeId' => $b3->id]], []), $adminB->id))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ReleaseSeatForOperator::class)->handle($booking, $adminB->id))->toThrow(AuthorizationException::class)
        ->and($booking->refresh()->resource_id)->toBe($a1->id)
        ->and($booking->state->value)->toBe('confirmed');
});
