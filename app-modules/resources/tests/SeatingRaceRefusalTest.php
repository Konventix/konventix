<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\ReleaseSeatForOperator;
use Konventix\Resources\Actions\TransferResourceBooking;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The race branches of the orga's seat Actions (#482): a database exclusion
 * or deadlock failure of the inner write becomes a `placeIds` refusal and the
 * transaction rolls back; any other query failure (here a unique violation)
 * is not a race and is re-thrown. The failure is injected at the inner write
 * through a model event of the booking write, so the race is simulated deterministically.
 *
 * @return array{0: string, 1: resource, 2: resource, 3: ResourceClaim, 4: ResourceBooking, 5: string}
 */
function raceRefusalScene(Brand $brand): array
{
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId, ['published_at' => now()]);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1, ClaimState::Placed);
    $booking = seatingBooking($a1, seatingWindow($eventId), $registrationId, $claim);

    return [$eventId, $a1, $b3, $claim, $booking, $brand->id];
}

function raceRefusalDesk(string $brandId): User
{
    $user = User::factory()->create();
    $names = [Permission::BookOnBehalf->value, Permission::ReleaseBookings->value];

    foreach ($names as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Seating release desk', 'guard_name' => 'web', 'brand_id' => $brandId]);
    $role->givePermissionTo($names);

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $brandId,
    ]);

    return $user;
}

function raceRefusalFailure(string $sqlState): QueryException
{
    return new QueryException(
        'pgsql',
        'insert into "resource_bookings"',
        [],
        new class('simulated', $sqlState) extends PDOException
        {
            public function __construct(string $message, string $sqlState)
            {
                parent::__construct($message);
                $this->code = $sqlState;
            }
        },
    );
}

/** The booking and claim rows as they were before the attempt. */
function raceRefusalUnchanged(ResourceBooking $booking, ResourceClaim $claim): void
{
    expect($booking->refresh()->state)->toBe(BookingState::Confirmed)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed)
        ->and($claim->operator_changed_at)->toBeNull()
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->count())->toBe(1);
}

it('refuses a move whose new hold hits the exclusion constraint and keeps the old seat', function (string $sqlState): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [, , $b3, $claim, $booking, $brandId] = raceRefusalScene($brand);
    $desk = raceRefusalDesk($brandId);
    $failure = raceRefusalFailure($sqlState);
    ResourceBooking::creating(static fn () => throw $failure);

    $errors = seatingRefusal(fn () => app(TransferResourceBooking::class)->handle($booking, $b3, $desk->id));

    expect($errors['placeIds'][0])->toBe('Place B-03 has just been taken by someone else.');
    raceRefusalUnchanged($booking, $claim);
})->with(['exclusion violation' => '23P01', 'deadlock' => '40P01']);

it('re-throws an unrelated query failure of the move', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [, , $b3, $claim, $booking, $brandId] = raceRefusalScene($brand);
    $desk = raceRefusalDesk($brandId);
    $failure = raceRefusalFailure('23505');
    ResourceBooking::creating(static fn () => throw $failure);

    expect(fn () => app(TransferResourceBooking::class)->handle($booking, $b3, $desk->id))->toThrow(QueryException::class);
    raceRefusalUnchanged($booking, $claim);
});

it('refuses a placement whose hold hits the exclusion constraint and books nothing', function (string $sqlState): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [, , $b3, $claim, $booking, $brandId] = raceRefusalScene($brand);
    $desk = raceRefusalDesk($brandId);
    // Placing needs a free slot on the claim: give the seat back first.
    $booking->forceFill(['state' => BookingState::Released])->save();
    $claim->forceFill(['state' => ClaimState::Unplaced])->save();
    $failure = raceRefusalFailure($sqlState);
    ResourceBooking::creating(static fn () => throw $failure);

    $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle(
        $claim,
        new OperatorPlacementData([['admissionId' => null, 'placeId' => $b3->id]], []),
        $desk->id,
    ));

    expect($errors['placeIds'][0])->toBe('Place B-03 has just been taken by someone else.')
        ->and($claim->refresh()->state)->toBe(ClaimState::Unplaced)
        ->and($claim->operator_changed_at)->toBeNull()
        ->and(ResourceBooking::withoutBrandScope()->where('resource_id', $b3->id)->count())->toBe(0);
})->with(['exclusion violation' => '23P01', 'deadlock' => '40P01']);

it('re-throws an unrelated query failure of the placement', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [, , $b3, $claim, $booking, $brandId] = raceRefusalScene($brand);
    $desk = raceRefusalDesk($brandId);
    $booking->forceFill(['state' => BookingState::Released])->save();
    $claim->forceFill(['state' => ClaimState::Unplaced])->save();
    $failure = raceRefusalFailure('23505');
    ResourceBooking::creating(static fn () => throw $failure);

    expect(fn () => app(PlaceClaimForOperator::class)->handle(
        $claim,
        new OperatorPlacementData([['admissionId' => null, 'placeId' => $b3->id]], []),
        $desk->id,
    ))->toThrow(QueryException::class);
    expect($claim->refresh()->state)->toBe(ClaimState::Unplaced);
});

it('refuses a release whose write hits the exclusion constraint and keeps the seat', function (string $sqlState): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [, , , $claim, $booking, $brandId] = raceRefusalScene($brand);
    $desk = raceRefusalDesk($brandId);
    $failure = raceRefusalFailure($sqlState);
    ResourceBooking::updating(static fn () => throw $failure);

    $errors = seatingRefusal(fn () => app(ReleaseSeatForOperator::class)->handle($booking, $desk->id));

    expect($errors['placeIds'][0])->toBe('The seat on place A-01 is being changed by someone else; please try again.');
    raceRefusalUnchanged($booking, $claim);
})->with(['exclusion violation' => '23P01', 'deadlock' => '40P01']);

it('re-throws an unrelated query failure of the release', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [, , , $claim, $booking, $brandId] = raceRefusalScene($brand);
    $desk = raceRefusalDesk($brandId);
    $failure = raceRefusalFailure('23505');
    ResourceBooking::updating(static fn () => throw $failure);

    expect(fn () => app(ReleaseSeatForOperator::class)->handle($booking, $desk->id))->toThrow(QueryException::class);
    raceRefusalUnchanged($booking, $claim);
});
