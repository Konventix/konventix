<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Resources\Actions\AssignPlacesToRegistration;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Support\OnBehalfCapability;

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
