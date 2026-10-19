<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\AssignPlacesToRegistration;
use Konventix\Resources\Actions\AssignPlaceToAdmission;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Queries\MyAdmissionSeatQuery;
use Konventix\Resources\Queries\MySeatClaimQuery;
use Konventix\Resources\Support\BuildSeatSummary;
use Konventix\Resources\Support\BuildTicketSeat;
use Konventix\Resources\Support\SeatPickerReader;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 step 3 for the participant surface of Resources (addendum §2.2,
 * §2.3, R12, R16, R18): one allow and one denial per seat-pick Action, a
 * foreign row per own-row Query, the picker's reader, the two participant
 * slots and the CLI actors. The route behaviour (404 for a stranger, a
 * released claim, a revoked ticket) stays pinned by SeatPickPageTest and
 * AdmissionSeatControllerTest. Helper names prefixed `resourcesParticipant`:
 * Pest helpers are process-global.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
});

/**
 * @return array{scene: array<string, mixed>, holder: User, admission: ResourceAdmission}
 */
function resourcesParticipantTicket(Brand $brand): array
{
    $scene = seatPickScene($brand, places: 3, quantity: 2);
    $holder = User::factory()->create();
    $admission = seatingAdmission($scene['registrationId'], $scene['eventId'], (string) $holder->getKey(), (string) $scene['user']->getKey());

    return ['scene' => $scene, 'holder' => $holder, 'admission' => $admission];
}

it('refuses AssignPlacesToRegistration to somebody who is not the claim\'s registrant, audited and logged', function (): void {
    $scene = seatPickScene($this->brand);

    resourcesAssertDenied(
        AssignPlacesToRegistration::class,
        $scene['claim'],
        [$scene['places'][0]->getKey()],
        AssignPlacesToRegistration::ACTOR_REGISTRANT,
        (string) Str::ulid(),
    );

    expect(ResourceBooking::query()->count())->toBe(0);
});

it('refuses a registrant who picks in somebody else\'s name', function (): void {
    $scene = seatPickScene($this->brand);
    Log::spy();
    $this->actingAs($scene['user']);

    expect(fn () => app(ActionDispatcher::class)->dispatch(
        AssignPlacesToRegistration::class,
        $scene['claim'],
        [$scene['places'][0]->getKey()],
        AssignPlacesToRegistration::ACTOR_REGISTRANT,
        (string) Str::ulid(),
    ))->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged(AssignPlacesToRegistration::class);
});

it('refuses operator mode to a person without book-on-behalf', function (): void {
    $scene = seatPickScene($this->brand);
    Log::spy();
    $this->actingAs($scene['user']);

    expect(fn () => app(ActionDispatcher::class)->dispatch(
        AssignPlacesToRegistration::class,
        $scene['claim'],
        [$scene['places'][0]->getKey()],
        AssignPlacesToRegistration::ACTOR_OPERATOR,
        (string) $scene['user']->getKey(),
    ))->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged(AssignPlacesToRegistration::class);
    expect(ResourceBooking::query()->count())->toBe(0);
});

it('lets the registrant pick through the dispatcher', function (): void {
    $scene = seatPickScene($this->brand);
    $this->actingAs($scene['user']);

    $bookings = app(ActionDispatcher::class)->dispatch(
        AssignPlacesToRegistration::class,
        $scene['claim'],
        [$scene['places'][0]->getKey()],
        AssignPlacesToRegistration::ACTOR_REGISTRANT,
        (string) $scene['user']->getKey(),
    );

    expect($bookings)->toHaveCount(1)
        ->and($scene['claim']->fresh()->state)->toBe(ClaimState::Placed);
});

it('lets a holder of book-on-behalf place as operator, and the named CLI actor place with no user', function (): void {
    $scene = seatPickScene($this->brand, places: 3, quantity: 2);
    $desk = seatingUserWithBookOnBehalf($this->brand->id);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->brand->id);
    $this->actingAs($desk);

    $first = app(ActionDispatcher::class)->dispatch(
        AssignPlacesToRegistration::class,
        $scene['claim'],
        [$scene['places'][0]->getKey()],
        AssignPlacesToRegistration::ACTOR_OPERATOR,
        (string) $desk->getKey(),
    );

    $second = app(ActionDispatcher::class)->as(Actor::system('resources:assign-place'))->dispatch(
        AssignPlacesToRegistration::class,
        $scene['claim'],
        [$scene['places'][1]->getKey()],
        AssignPlacesToRegistration::ACTOR_OPERATOR,
        null,
    );

    expect($first)->toHaveCount(1)
        ->and($second)->toHaveCount(1)
        ->and($second[0]->resource_id)->toBe($scene['places'][1]->getKey());
});

it('refuses AssignPlaceToAdmission to a stranger, audited and logged', function (): void {
    ['scene' => $scene, 'admission' => $admission] = resourcesParticipantTicket($this->brand);

    resourcesAssertDenied(
        AssignPlaceToAdmission::class,
        $scene['claim'],
        $admission,
        $scene['places'][0]->getKey(),
        AssignPlaceToAdmission::ACTOR_REGISTRANT,
        (string) Str::ulid(),
    );

    expect(ResourceBooking::query()->count())->toBe(0);
});

it('lets the ticket\'s holder and the group\'s manager seat a ticket, and the system actor too', function (): void {
    ['scene' => $scene, 'holder' => $holder, 'admission' => $admission] = resourcesParticipantTicket($this->brand);
    $dispatcher = app(ActionDispatcher::class);

    $this->actingAs($holder);
    $byHolder = $dispatcher->dispatch(AssignPlaceToAdmission::class, $scene['claim'], $admission, $scene['places'][0]->getKey(), AssignPlaceToAdmission::ACTOR_REGISTRANT, (string) $holder->getKey());

    $this->actingAs($scene['user']);
    $byManager = $dispatcher->dispatch(AssignPlaceToAdmission::class, $scene['claim'], $admission, $scene['places'][1]->getKey(), AssignPlaceToAdmission::ACTOR_REGISTRANT, (string) $scene['user']->getKey());

    $bySystem = $dispatcher->as(Actor::system('resources:assign-place'))->dispatch(AssignPlaceToAdmission::class, $scene['claim'], $admission, null, AssignPlaceToAdmission::ACTOR_OPERATOR, null);

    expect($byHolder?->resource_id)->toBe($scene['places'][0]->getKey())
        ->and($byManager?->resource_id)->toBe($scene['places'][1]->getKey())
        ->and($bySystem)->toBeNull();
});

it('reads only the signed-in registrant\'s live claim (MySeatClaimQuery)', function (): void {
    $scene = seatPickScene($this->brand);
    $dispatcher = app(ActionDispatcher::class);

    $this->actingAs($scene['user']);

    expect($dispatcher->query(MySeatClaimQuery::class, $scene['registrationId'])->first()?->id)->toBe($scene['claim']->id)
        ->and($dispatcher->query(MySeatClaimQuery::class, (string) Str::ulid())->exists())->toBeFalse();

    $this->actingAs(User::factory()->create());

    expect(fn () => $dispatcher->query(MySeatClaimQuery::class, $scene['registrationId'])->firstOrFail())->toThrow(ModelNotFoundException::class);

    $scene['claim']->forceFill(['state' => ClaimState::Released])->save();
    $this->actingAs($scene['user']);

    expect($dispatcher->query(MySeatClaimQuery::class, $scene['registrationId'])->exists())->toBeFalse();
});

it('answers MySeatClaimQuery nothing for a system actor and nothing on another brand', function (): void {
    $scene = seatPickScene($this->brand);
    $dispatcher = app(ActionDispatcher::class);
    $other = Brand::factory()->withDomain('other-seat-brand.test')->create();

    $this->actingAs($scene['user']);
    $onOtherBrand = app(BrandContext::class)->withBrand($other, fn () => $dispatcher->query(MySeatClaimQuery::class, $scene['registrationId'])->exists());

    expect($dispatcher->as(Actor::system('resources:test'))->query(MySeatClaimQuery::class, $scene['registrationId'])->exists())->toBeFalse()
        ->and($onOtherBrand)->toBeFalse();
});

it('reads a ticket for its holder and for the claim\'s registrant only (MyAdmissionSeatQuery)', function (): void {
    ['scene' => $scene, 'holder' => $holder, 'admission' => $admission] = resourcesParticipantTicket($this->brand);
    $dispatcher = app(ActionDispatcher::class);

    $this->actingAs($holder);
    expect($dispatcher->query(MyAdmissionSeatQuery::class, $admission->id)->first()?->id)->toBe($admission->id);

    $this->actingAs($scene['user']);
    expect($dispatcher->query(MyAdmissionSeatQuery::class, $admission->id)->first()?->id)->toBe($admission->id);

    $this->actingAs(User::factory()->create());
    expect(fn () => $dispatcher->query(MyAdmissionSeatQuery::class, $admission->id)->firstOrFail())->toThrow(ModelNotFoundException::class);
});

it('answers MyAdmissionSeatQuery nothing for a revoked ticket, a crew admission, a ticket without a live claim', function (): void {
    ['scene' => $scene, 'holder' => $holder, 'admission' => $admission] = resourcesParticipantTicket($this->brand);
    $dispatcher = app(ActionDispatcher::class);
    $this->actingAs($holder);

    $crew = new ResourceAdmission([
        'id' => (string) Str::ulid(),
        'registration_id' => null,
        'event_id' => $scene['eventId'],
        'holder_user_id' => (string) $holder->getKey(),
        'state' => ResourceAdmission::STATE_ASSIGNED,
    ]);
    $crew->forceFill(['brand_id' => $this->brand->id])->save();
    $claimless = seatingAdmission((string) Str::ulid(), $scene['eventId'], (string) $holder->getKey());

    expect($dispatcher->query(MyAdmissionSeatQuery::class, $crew->id)->exists())->toBeFalse()
        ->and($dispatcher->query(MyAdmissionSeatQuery::class, $claimless->id)->exists())->toBeFalse();

    $admission->forceFill(['state' => ResourceAdmission::STATE_REVOKED])->save();

    expect($dispatcher->query(MyAdmissionSeatQuery::class, $admission->id)->exists())->toBeFalse();

    $admission->forceFill(['state' => ResourceAdmission::STATE_ASSIGNED])->save();
    $scene['claim']->forceFill(['state' => ClaimState::Released])->save();

    expect($dispatcher->query(MyAdmissionSeatQuery::class, $admission->id)->exists())->toBeFalse();
});

it('builds the picker data for a proven claim, per registration and per ticket', function (): void {
    ['scene' => $scene, 'admission' => $admission] = resourcesParticipantTicket($this->brand);
    $reader = app(SeatPickerReader::class);
    $own = seatingBooking($scene['places'][0], $scene['window'], $scene['registrationId'], $scene['claim']);
    $own->forceFill(['admission_id' => $admission->id])->save();
    seatingBooking($scene['places'][1], $scene['window'], $scene['registrationId'], $scene['claim']);

    $perRegistration = $reader->pickerData($scene['claim']);
    $perTicket = $reader->pickerData($scene['claim'], $admission);

    expect($perRegistration->registrationId)->toBe($scene['registrationId'])
        ->and($perRegistration->admissionId)->toBeNull()
        ->and($perRegistration->maxPlaces)->toBeNull()
        ->and($perRegistration->categories)->toHaveCount(1)
        ->and($perRegistration->plans)->toHaveCount(1)
        ->and($perRegistration->currentPlaceIds)->toEqualCanonicalizing([$scene['places'][0]->getKey(), $scene['places'][1]->getKey()])
        ->and($perTicket->admissionId)->toBe($admission->id)
        ->and($perTicket->maxPlaces)->toBe(1)
        ->and($perTicket->currentPlaceIds)->toBe([$scene['places'][0]->getKey()])
        ->and($reader->claimOfAdmission($admission)->id)->toBe($scene['claim']->id);

    $scene['claim']->forceFill(['state' => ClaimState::Released])->save();

    expect(fn () => $reader->claimOfAdmission($admission))->toThrow(ModelNotFoundException::class);
});

it('fills the registration seat slot only for the registrant, and nothing when nobody is signed in', function (): void {
    $scene = seatPickScene($this->brand);
    $slot = app(BuildSeatSummary::class);

    expect($slot->handle($scene['registrationId']))->toBeNull();

    $this->actingAs(User::factory()->create());
    expect($slot->handle($scene['registrationId']))->toBeNull();

    $this->actingAs($scene['user']);
    $summary = $slot->handle($scene['registrationId']);

    expect($summary)->not->toBeNull()
        ->and($summary->registrationId)->toBe($scene['registrationId'])
        ->and($summary->placeRefs)->toBe([]);
});

it('fills the ticket seat slot for the holder and the manager, not for a stranger or a guest', function (): void {
    ['scene' => $scene, 'holder' => $holder, 'admission' => $admission] = resourcesParticipantTicket($this->brand);
    $slot = app(BuildTicketSeat::class);

    expect($slot->handle($admission->id))->toBeNull();

    $this->actingAs(User::factory()->create());
    expect($slot->handle($admission->id))->toBeNull();

    $this->actingAs($holder);
    expect($slot->handle($admission->id)?->admissionId)->toBe($admission->id);

    $this->actingAs($scene['user']);
    $seat = $slot->handle($admission->id);
    expect($seat)->not->toBeNull()->and($seat->placeLabel)->toBeNull();
});

it('answers 404 to a stranger on every picker route, registration and ticket alike', function (): void {
    ['scene' => $scene, 'admission' => $admission] = resourcesParticipantTicket($this->brand);
    $registration = $scene['registrationId'];
    $placeId = (string) $scene['places'][0]->getKey();
    $this->actingAs(User::factory()->create());

    $this->get("/my/registrations/{$registration}/seat")->assertNotFound();
    $this->post("/my/registrations/{$registration}/seat", ['placeIds' => [$placeId]])->assertNotFound();
    $this->get("/my/registrations/{$registration}/seat/availability")->assertNotFound();
    $this->get("/my/admissions/{$admission->id}/seat")->assertNotFound();
    $this->post("/my/admissions/{$admission->id}/seat", ['placeIds' => [$placeId]])->assertNotFound();
    $this->delete("/my/admissions/{$admission->id}/seat")->assertNotFound();
    $this->get("/my/admissions/{$admission->id}/seat/availability")->assertNotFound();

    expect(ResourceBooking::withoutBrandScope()->where('registration_id', $registration)->count())->toBe(0);
});

it('places through resources:assign-place as the system actor of that name', function (): void {
    $scene = seatPickScene($this->brand);

    $actors = resourcesActorsWriting(['resource_bookings'], fn () => Artisan::call('resources:assign-place', [
        'registration' => $scene['registrationId'],
        'refs' => ['A-01'],
    ]));

    expect($actors)->toBe(['resources:assign-place'])
        ->and(ResourceBooking::withoutBrandScope()->where('registration_id', $scene['registrationId'])->count())->toBe(1);
});

it('runs one probe worker as resources:probe-seat-race', function (): void {
    $scene = seatPickScene($this->brand);

    $actors = resourcesActorsWriting(['resource_bookings'], fn () => Artisan::call('resources:probe-seat-race', [
        'place' => $scene['places'][0]->getKey(),
        '--worker' => true,
        '--claim' => $scene['claim']->id,
    ]));

    expect($actors)->toBe(['resources:probe-seat-race']);
});
