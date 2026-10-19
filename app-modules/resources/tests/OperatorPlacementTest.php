<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\ReleaseSeatForOperator;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Enums\SeatingMode;
use Konventix\Resources\Events\ResourceBookingRefused;
use Konventix\Resources\Events\SeatAssignedByOperator;
use Konventix\Resources\Events\SeatClaimPlaced;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;

/**
 * The orga places a registration on seats and gives single seats back
 * (#279): one outer transaction, capability checked first, audit after commit.
 *
 * @return array{0: string, 1: ResourceType, 2: Plan}
 */
function operatorScene(Brand $brand): array
{
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = seatingPlan($eventId, ['published_at' => now()]);

    return [$eventId, $type, $plan];
}

/**
 * @param  list<array{admissionId: ?string, placeId: string}>  $rows
 * @param  list<string>  $releaseAdmissionIds
 */
function operatorPlacement(array $rows, array $releaseAdmissionIds = []): OperatorPlacementData
{
    return new OperatorPlacementData($rows, $releaseAdmissionIds);
}

function operatorClaim(string $eventId, ResourceType $type, int $quantity = 2, SeatingMode $mode = SeatingMode::Pick, ClaimState $state = ClaimState::Unplaced): ResourceClaim
{
    return seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], $quantity, $state, $mode);
}

it('places an unplaced registration-level claim on two places and audits both refs', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $claim = operatorClaim($eventId, $type);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => null, 'placeId' => $a1->id],
        ['admissionId' => null, 'placeId' => $a2->id],
    ]), $desk->id);

    $entry = AuditLogEntry::query()->where('action', 'resources.seat.assigned')->sole();

    expect($claim->refresh()->state)->toBe(ClaimState::Placed)
        ->and($claim->operator_changed_at)->not->toBeNull()
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->where('state', BookingState::Confirmed)->count())->toBe(2)
        ->and($entry->actor_user_id)->toBe($desk->id)
        ->and($entry->subject_id)->toBe($claim->registration_id)
        ->and($entry->context['refs'])->toBe('A-01, A-02');
});

it('keeps the existing seat when the submitted set contains it plus a new place', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $claim = operatorClaim($eventId, $type, 2, state: ClaimState::Placed);
    seatingBooking($a1, seatingWindow($eventId), $claim->registration_id, $claim);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => null, 'placeId' => $a1->id],
        ['admissionId' => null, 'placeId' => $a2->id],
    ]), $desk->id);

    $live = ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->get();

    expect($live)->toHaveCount(2)
        ->and($live->pluck('resource_id')->all())->toEqualCanonicalizing([$a1->id, $a2->id])
        ->and($live->every(fn ($b) => $b->state === BookingState::Confirmed))->toBeTrue();
});

it('places a ticket-level claim with each seat bound to its admission', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $registrationId = seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id], quantity: 2)]);
    $claim = seatingClaimFor($registrationId);
    $first = seatingAdmission($registrationId, $eventId);
    $second = seatingAdmission($registrationId, $eventId);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $first->id, 'placeId' => $a1->id],
        ['admissionId' => $second->id, 'placeId' => $a2->id],
    ]), $desk->id);

    $byAdmission = ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->pluck('resource_id', 'admission_id');

    expect($byAdmission[$first->id])->toBe($a1->id)
        ->and($byAdmission[$second->id])->toBe($a2->id)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed)
        ->and($claim->operator_changed_at)->not->toBeNull();
});

it('refuses an admission of another registration and a revoked admission and books nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $registrationId = seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id], quantity: 2)]);
    $claim = seatingClaimFor($registrationId);
    $foreign = seatingAdmission((string) Str::ulid(), $eventId);
    $revoked = seatingAdmission($registrationId, $eventId, state: ResourceAdmission::STATE_REVOKED);
    $desk = seatingUserWithBookOnBehalf($brand->id);
    $before = ResourceBooking::withoutBrandScope()->count();

    foreach ([$foreign, $revoked] as $admission) {
        $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
            ['admissionId' => $admission->id, 'placeId' => $a1->id],
        ]), $desk->id));

        expect($errors)->toHaveKey('placeIds');
    }

    expect(ResourceBooking::withoutBrandScope()->count())->toBe($before)
        ->and($claim->refresh()->state)->toBe(ClaimState::Unplaced);
});

it('rolls the whole placement back when a later row is taken', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    seatingOccupy($a2);
    $registrationId = seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id], quantity: 2)]);
    $claim = seatingClaimFor($registrationId);
    $first = seatingAdmission($registrationId, $eventId);
    $second = seatingAdmission($registrationId, $eventId);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $first->id, 'placeId' => $a1->id],
        ['admissionId' => $second->id, 'placeId' => $a2->id],
    ]), $desk->id));

    expect($errors['placeIds'][0])->toContain('A-02')
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->count())->toBe(0)
        ->and($claim->refresh()->state)->toBe(ClaimState::Unplaced)
        ->and(AuditLogEntry::query()->where('action', 'resources.seat.assigned')->count())->toBe(0);
});

it('refuses more rows than the claim quantity', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $claim = operatorClaim($eventId, $type, 1);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => null, 'placeId' => $a1->id],
        ['admissionId' => null, 'placeId' => $a2->id],
    ]), $desk->id));

    expect($errors)->toHaveKey('placeIds')
        ->and(ResourceBooking::withoutBrandScope()->count())->toBe(0);
});

it('places an assign-mode claim for the operator', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $claim = operatorClaim($eventId, $type, 1, SeatingMode::Assign);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => null, 'placeId' => $a1->id],
    ]), $desk->id);

    expect($claim->refresh()->state)->toBe(ClaimState::Placed);
});

it('refuses placing without book-on-behalf', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $claim = operatorClaim($eventId, $type, 1);

    resourcesAssertDenied(PlaceClaimForOperator::class, $claim, operatorPlacement([
        ['admissionId' => null, 'placeId' => $a1->id],
    ]), (string) Str::ulid());

    expect(operatorLive($claim))->toHaveCount(0);
});

it('validates the placement data: present assignments, ulids, distinct places and releases', function (): void {
    $ulid = (string) Str::ulid();
    $rules = OperatorPlacementData::rules();

    expect($rules)->toHaveKeys(['assignments', 'assignments.*.placeId', 'assignments.*.admissionId']);

    $validate = fn (array $payload): bool => ! validator($payload, $rules)->fails();

    expect($validate(['assignments' => [['placeId' => $ulid, 'admissionId' => null]]]))->toBeTrue()
        ->and($validate(['assignments' => []]))->toBeTrue()
        ->and($validate([]))->toBeFalse()
        ->and($validate(['assignments' => [], 'releaseAdmissionIds' => [$ulid, $ulid]]))->toBeFalse()
        ->and($validate(['assignments' => [], 'releaseAdmissionIds' => ['nope']]))->toBeFalse()
        ->and($validate(['assignments' => [['placeId' => 'nope']]]))->toBeFalse()
        ->and($validate(['assignments' => [['placeId' => $ulid], ['placeId' => $ulid]]]))->toBeFalse();
});

it('releases one of two seats and keeps the claim placed, then unplaces on the last', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $claim = operatorClaim($eventId, $type, 2, state: ClaimState::Placed);
    $window = seatingWindow($eventId);
    $first = seatingBooking($a1, $window, $claim->registration_id, $claim);
    $second = seatingBooking($a2, $window, $claim->registration_id, $claim);
    $desk = operatorUserWithRelease($brand->id);

    app(ReleaseSeatForOperator::class)->handle($first, $desk->id);

    expect($first->refresh()->state)->toBe(BookingState::Released)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed)
        ->and($claim->operator_changed_at)->not->toBeNull();

    app(ReleaseSeatForOperator::class)->handle($second, $desk->id);

    $entries = AuditLogEntry::query()->where('action', 'resources.seat.released')->get();

    expect($claim->refresh()->state)->toBe(ClaimState::Unplaced)
        ->and($entries)->toHaveCount(2)
        ->and($entries->pluck('context.ref')->all())->toEqualCanonicalizing(['A-01', 'A-02'])
        ->and($entries->first()->actor_user_id)->toBe($desk->id);
});

it('refuses releasing without release-bookings', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $claim = operatorClaim($eventId, $type, 1, state: ClaimState::Placed);
    $booking = seatingBooking($a1, seatingWindow($eventId), $claim->registration_id, $claim);

    resourcesAssertDenied(ReleaseSeatForOperator::class, $booking, (string) Str::ulid());

    expect($booking->refresh()->state)->toBe(BookingState::Confirmed);
});

/**
 * A user holding `resources.release-bookings` on the brand, granted the way
 * `seatingUserWithBookOnBehalf` does it.
 */
function operatorUserWithRelease(string $brandId): User
{
    $user = User::factory()->create();

    Konventix\Platform\Models\Permission::query()->firstOrCreate(['name' => Permission::ReleaseBookings->value, 'guard_name' => 'web']);

    $role = Role::query()->create([
        'name' => 'Release desk '.Str::lower(Str::random(4)),
        'guard_name' => 'web',
        'brand_id' => $brandId,
    ]);
    $role->givePermissionTo([Permission::ReleaseBookings->value]);

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $brandId,
    ]);

    return $user;
}

it('refuses malformed placements and books nothing', function (string $case): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $registrationId = seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id], quantity: 2)]);
    $claim = seatingClaimFor($registrationId);
    $admission = seatingAdmission($registrationId, $eventId);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $rows = match ($case) {
        'duplicate admission' => [
            ['admissionId' => $admission->id, 'placeId' => $a1->id],
            ['admissionId' => $admission->id, 'placeId' => $a2->id],
        ],
        'empty' => [],
    };

    $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement($rows), $desk->id));

    expect($errors)->toHaveKey('placeIds')
        ->and(ResourceBooking::withoutBrandScope()->count())->toBe(0)
        ->and($claim->refresh()->state)->toBe(ClaimState::Unplaced);
})->with(['duplicate admission', 'empty']);

it('refuses releasing a seat of a released claim and leaves the claim alone', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $claim = operatorClaim($eventId, $type, 1, state: ClaimState::Released);
    $booking = seatingBooking($a1, seatingWindow($eventId), $claim->registration_id, $claim);
    $desk = operatorUserWithRelease($brand->id);

    $errors = seatingRefusal(fn () => app(ReleaseSeatForOperator::class)->handle($booking, $desk->id));

    expect($errors)->toHaveKey('placeIds')
        ->and($claim->refresh()->state)->toBe(ClaimState::Released)
        ->and($booking->refresh()->state)->toBe(BookingState::Confirmed);
});

it('places mixed rows: a ticket seat plus an extra seat without a ticket', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $registrationId = seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id], quantity: 2)]);
    $claim = seatingClaimFor($registrationId);
    $admission = seatingAdmission($registrationId, $eventId);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $admission->id, 'placeId' => $a1->id],
        ['admissionId' => null, 'placeId' => $a2->id],
    ]), $desk->id);

    $live = ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->pluck('admission_id', 'resource_id');

    expect($live)->toHaveCount(2)
        ->and($live[$a1->id])->toBe($admission->id)
        ->and($live[$a2->id])->toBeNull()
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed);

    // Resubmitting the same rows keeps both; dropping the extra row releases only it.
    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $admission->id, 'placeId' => $a1->id],
        ['admissionId' => null, 'placeId' => $a2->id],
    ]), $desk->id);
    expect(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->count())->toBe(2);
});

it('keeps a pre-binding unbound seat booked when the ticket rows are placed around it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $registrationId = seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id], quantity: 2)]);
    $claim = seatingClaimFor($registrationId);
    $admission = seatingAdmission($registrationId, $eventId);
    seatingBooking($a1, seatingWindow($eventId), $registrationId, $claim);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $admission->id, 'placeId' => $a2->id],
        ['admissionId' => null, 'placeId' => $a1->id],
    ]), $desk->id);

    $live = ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->pluck('admission_id', 'resource_id');

    expect($live)->toHaveCount(2)
        ->and($live[$a2->id])->toBe($admission->id)
        ->and($live[$a1->id])->toBeNull();
});

it('records previous and new refs when placing over a partially placed claim', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $b1 = seatingPlaceRow($plan, $type, 'B-01');
    $claim = operatorClaim($eventId, $type, 2, state: ClaimState::Placed);
    seatingBooking($a1, seatingWindow($eventId), $claim->registration_id, $claim);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => null, 'placeId' => $b1->id],
        ['admissionId' => null, 'placeId' => $a2->id],
    ]), $desk->id);

    $entry = AuditLogEntry::query()->where('action', 'resources.seat.assigned')->sole();

    expect($entry->context['previous_refs'])->toBe('A-01')
        ->and($entry->context['refs'])->toBe('A-02, B-01');
});

it('releases only the extra seat when a mixed placement drops it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $registrationId = seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id], quantity: 2)]);
    $claim = seatingClaimFor($registrationId);
    $admission = seatingAdmission($registrationId, $eventId);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $admission->id, 'placeId' => $a1->id],
        ['admissionId' => null, 'placeId' => $a2->id],
    ]), $desk->id);
    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $admission->id, 'placeId' => $a1->id],
    ]), $desk->id);

    $live = ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->pluck('admission_id', 'resource_id');

    expect($live->keys()->all())->toBe([$a1->id])
        ->and($live[$a1->id])->toBe($admission->id)
        ->and(ResourceBooking::withoutBrandScope()->where('resource_id', $a2->id)->sole()->state)->toBe(BookingState::Released);
});

it('turns a deadlock while placing into a placeIds refusal naming the place', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $claim = operatorClaim($eventId, $type, 1);
    $desk = seatingUserWithBookOnBehalf($brand->id);
    ResourceClaim::saving(static fn () => throw new DeadlockException('simulated'));

    $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => null, 'placeId' => $a1->id],
    ]), $desk->id));

    expect($errors['placeIds'][0])->toContain('A-01')
        ->and(AuditLogEntry::query()->where('action', 'resources.seat.assigned')->count())->toBe(0);
});

/**
 * A ticket-level claim with the given tickets seated on the given places
 * (one booking per ticket, admission bound).
 *
 * @param  list<Konventix\Resources\Models\Resource>  $places
 * @return array{0: ResourceClaim, 1: list<ResourceAdmission>, 2: string, 3: ResourceEventWindow}
 */
function operatorSeatedTickets(string $eventId, ResourceType $type, Brand $brand, array $places, int $quantity): array
{
    $registrationId = seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id], quantity: $quantity)]);
    $claim = seatingClaimFor($registrationId);
    $window = seatingWindow($eventId);
    $tickets = [];

    foreach ($places as $place) {
        $ticket = seatingAdmission($registrationId, $eventId);
        $booking = seatingBooking($place, $window, $registrationId, $claim);
        $booking->forceFill(['admission_id' => $ticket->id])->save();
        $tickets[] = $ticket;
    }

    $claim->forceFill(['state' => ClaimState::Placed])->save();

    return [$claim, $tickets, $registrationId, $window];
}

function operatorUserWithBookAndRelease(string $brandId): User
{
    $user = User::factory()->create();
    $names = [Permission::BookOnBehalf->value, Permission::ReleaseBookings->value];

    foreach ($names as $name) {
        Konventix\Platform\Models\Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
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

/**
 * @return Collection<string, ?string> resource id => admission id
 */
function operatorLive(ResourceClaim $claim): Collection
{
    return ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->pluck('admission_id', 'resource_id');
}

it('swaps two tickets\' seats in one save', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    $b = seatingPlaceRow($plan, $type, 'A-02');
    [$claim, [$t1, $t2]] = operatorSeatedTickets($eventId, $type, $brand, [$a, $b], 2);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $t1->id, 'placeId' => $b->id],
        ['admissionId' => $t2->id, 'placeId' => $a->id],
    ]), $desk->id);

    $live = operatorLive($claim);

    expect($live[$b->id])->toBe($t1->id)
        ->and($live[$a->id])->toBe($t2->id)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed);
});

it('swaps while an extra seat stays put', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    $b = seatingPlaceRow($plan, $type, 'A-02');
    $c = seatingPlaceRow($plan, $type, 'A-03');
    [$claim, [$t1, $t2], , $window] = operatorSeatedTickets($eventId, $type, $brand, [$a, $b], 3);
    $extra = seatingBooking($c, $window, $claim->registration_id, $claim);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $t1->id, 'placeId' => $b->id],
        ['admissionId' => $t2->id, 'placeId' => $a->id],
        ['admissionId' => null, 'placeId' => $c->id],
    ]), $desk->id);

    $live = operatorLive($claim);

    expect($live[$b->id])->toBe($t1->id)
        ->and($live[$a->id])->toBe($t2->id)
        ->and($extra->refresh()->state)->toBe(BookingState::Confirmed)
        ->and(ResourceBooking::withoutBrandScope()->where('resource_id', $c->id)->count())->toBe(1)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed);
});

it('rolls a swap back when the third row is taken', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    $b = seatingPlaceRow($plan, $type, 'A-02');
    $c = seatingPlaceRow($plan, $type, 'A-03');
    seatingOccupy($c);
    [$claim, [$t1, $t2]] = operatorSeatedTickets($eventId, $type, $brand, [$a, $b], 3);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $t1->id, 'placeId' => $b->id],
        ['admissionId' => $t2->id, 'placeId' => $a->id],
        ['admissionId' => null, 'placeId' => $c->id],
    ]), $desk->id));

    $live = operatorLive($claim);

    expect($errors)->toHaveKey('placeIds')
        ->and($live[$a->id])->toBe($t1->id)
        ->and($live[$b->id])->toBe($t2->id)
        ->and($live)->toHaveCount(2);
});

it('frees a cleared ticket\'s seat', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    [$claim, [$t1]] = operatorSeatedTickets($eventId, $type, $brand, [$a], 1);
    $desk = operatorUserWithBookAndRelease($brand->id);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([], [$t1->id]), $desk->id);

    expect(operatorLive($claim))->toHaveCount(0)
        ->and($claim->refresh()->state)->toBe(ClaimState::Unplaced)
        ->and($claim->operator_changed_at)->not->toBeNull();
});

it('refuses to free a ticket\'s seat without the release capability', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    [$claim, [$t1]] = operatorSeatedTickets($eventId, $type, $brand, [$a], 1);
    [$operator, $desk] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf']);
    resourcesConsoleSignIn($operator, $desk);

    expect(fn () => app(ActionDispatcher::class)->dispatch(PlaceClaimForOperator::class, $claim, operatorPlacement([], [$t1->id]), (string) $desk->getKey()))
        ->toThrow(AuthorizationDenied::class)
        ->and(operatorLive($claim))->toHaveCount(1)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed);
});

it('refuses a ticket that sits through the other live claim', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    $b = seatingPlaceRow($plan, $type, 'A-02');
    [$original, [$t1], $registrationId] = operatorSeatedTickets($eventId, $type, $brand, [$a], 1);
    $amendment = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1, amendmentId: (string) Str::ulid());
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle($amendment, operatorPlacement([
        ['admissionId' => $t1->id, 'placeId' => $b->id],
    ]), $desk->id));

    expect($errors['placeIds'][0])->toContain('another booking')
        ->and(operatorLive($amendment))->toHaveCount(0)
        ->and(operatorLive($original)[$a->id])->toBe($t1->id);
});

it('names the place ref when an unbound place is not allowed', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    $b = seatingPlaceRow($plan, $type, 'A-02', ['blocked' => true]);
    [$claim, [$t1]] = operatorSeatedTickets($eventId, $type, $brand, [$a], 2);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $t1->id, 'placeId' => $a->id],
        ['admissionId' => null, 'placeId' => $b->id],
    ]), $desk->id));

    expect($errors['placeIds'][0])->toContain('A-02')->not->toContain($b->id);
});

it('announces unbound holds as SeatClaimPlaced', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    $b = seatingPlaceRow($plan, $type, 'A-02');
    [$claim, [$t1]] = operatorSeatedTickets($eventId, $type, $brand, [$a], 2);
    $desk = seatingUserWithBookOnBehalf($brand->id);
    Event::fake([SeatClaimPlaced::class]);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $t1->id, 'placeId' => $a->id],
        ['admissionId' => null, 'placeId' => $b->id],
    ]), $desk->id);

    Event::assertDispatched(SeatClaimPlaced::class, fn (SeatClaimPlaced $event): bool => $event->claimId === $claim->id && $event->placeIds === [$b->id]);
});

it('refuses to drop a ticket\'s seat by submitting only an unbound row', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    $b = seatingPlaceRow($plan, $type, 'A-02');
    [$claim, [$t1]] = operatorSeatedTickets($eventId, $type, $brand, [$a], 2);
    $desk = operatorUserWithBookAndRelease($brand->id);

    $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => null, 'placeId' => $b->id],
    ]), $desk->id));

    expect($errors)->toHaveKey('placeIds')
        ->and(operatorLive($claim)->all())->toBe([$a->id => $t1->id]);
});

it('does nothing, stamps nothing and announces nothing when the placement changes nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    $b = seatingPlaceRow($plan, $type, 'A-02');
    [$claim, [$t1, $t2]] = operatorSeatedTickets($eventId, $type, $brand, [$a, $b], 2);
    $desk = seatingUserWithBookOnBehalf($brand->id);
    Event::fake([SeatAssignedByOperator::class]);

    app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $t1->id, 'placeId' => $a->id],
        ['admissionId' => $t2->id, 'placeId' => $b->id],
    ]), $desk->id);

    Event::assertNotDispatched(SeatAssignedByOperator::class);

    expect($claim->refresh()->operator_changed_at)->toBeNull()
        ->and(operatorLive($claim))->toHaveCount(2);
});

it('refuses a move onto a place a non-moving sibling ticket holds, without a booking refusal', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = operatorScene($brand);
    $a = seatingPlaceRow($plan, $type, 'A-01');
    $b = seatingPlaceRow($plan, $type, 'A-02');
    [$claim, [$t1, $t2]] = operatorSeatedTickets($eventId, $type, $brand, [$a, $b], 2);
    $desk = seatingUserWithBookOnBehalf($brand->id);
    Event::fake([ResourceBookingRefused::class]);

    $errors = seatingRefusal(fn () => app(PlaceClaimForOperator::class)->handle($claim, operatorPlacement([
        ['admissionId' => $t1->id, 'placeId' => $b->id],
    ]), $desk->id));

    Event::assertNotDispatched(ResourceBookingRefused::class);

    $live = operatorLive($claim);

    expect($errors['placeIds'][0])->toContain('A-02')->toContain('another ticket')
        ->and($live[$a->id])->toBe($t1->id)
        ->and($live[$b->id])->toBe($t2->id);
});
