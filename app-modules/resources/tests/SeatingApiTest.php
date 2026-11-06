<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Seating\SeatUnitAdjustment;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Resources\Actions\AssignPlaceToAdmission;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\ReservePlaceForOperator;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Laravel\Pennant\Feature;

/**
 * The seat console through the token API (#739): the reads, the organiser's
 * seat writes and the plan writes, each over the console's own Query or
 * Action. The picker and seat rules are the Actions' and have their own
 * tests; what is tested here is that the API reaches them, answers with what
 * they decided and refuses what the console refuses: no capability, another
 * brand's row, a seat that is taken, a stale plan version.
 *
 * Helpers prefixed `seatApi*` (Pest helpers are process-global).
 */
const SEAT_API_ALL = [
    'resources.view-resources', 'resources.manage-plans', 'resources.book-on-behalf', 'resources.release-bookings',
];

/**
 * A brand 'sxlan' under the token's operator, an event with a published plan of
 * three places, and an unplaced claim of two seats.
 *
 * @param  list<string>  $permissions
 * @return array{brand: Brand, secret: string, eventId: string, type: ResourceType, plan: Plan, places: list<resource>, claim: ResourceClaim}
 */
function seatApiEnter(Brand $brand): void
{
    app(BrandContext::class)->set($brand);
    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('resources'));
}

function seatApiScene(object $test, array $permissions = SEAT_API_ALL): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    seatApiEnter($brand);

    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = seatingPlan($eventId, ['published_at' => now()]);
    $places = [seatingPlaceRow($plan, $type, 'A-01'), seatingPlaceRow($plan, $type, 'A-02'), seatingPlaceRow($plan, $type, 'A-03')];
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 2);

    return ['brand' => $brand, 'secret' => $secret, 'eventId' => $eventId, 'type' => $type, 'plan' => $plan, 'places' => $places, 'claim' => $claim];
}

/** The quota Registration would adjust for a row move: a ledger that always agrees. */
function seatApiLedger(): void
{
    app()->instance(SeatUnitLedger::class, new class implements SeatUnitLedger
    {
        public function adjust(string $brandId, string $registrationId, int $seatUnits, string $changeId): SeatUnitAdjustment
        {
            return SeatUnitAdjustment::applied(10, $seatUnits);
        }
    });
}

/** The claim's occupying places by ref. */
function seatApiHeld(ResourceClaim $claim): array
{
    return ResourceBooking::withoutBrandScope()
        ->where('claim_id', $claim->id)
        ->whereIn('state', BookingState::occupyingValues())
        ->get()
        ->map(fn (ResourceBooking $booking): string => (string) Resource::withoutBrandScope()->whereKey($booking->resource_id)->value('ref'))
        ->sort()->values()->all();
}

function seatApiPlace(ResourceClaim $claim, Resource ...$places): void
{
    app(PlaceClaimForOperator::class)->handle($claim, new OperatorPlacementData(
        array_map(fn (Resource $place): array => ['admissionId' => null, 'placeId' => $place->id], $places),
    ), null);
}

beforeEach(function (): void {
    Mail::fake();
});

// -- reads ------------------------------------------------------------------

it('answers the seat figures, the unplaced claims and the plan list of the console', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);

    $this->getJson(apiUrl("brands/sxlan/events/{$scene['eventId']}/seat-stats"), $headers)->assertOk()
        ->assertJsonPath('data.plans.0.places', 3)
        ->assertJsonPath('data.plans.0.free', 3)
        ->assertJsonPath('data.unplaced', 1)
        ->assertJsonPath('data.total.places', 3);

    $this->getJson(apiUrl("brands/sxlan/events/{$scene['eventId']}/unplaced-seat-claims"), $headers)->assertOk()
        ->assertJsonPath('data.claims.0.id', $scene['claim']->id)
        ->assertJsonPath('data.claims.0.quantity', 2)
        ->assertJsonPath('data.claims.0.isRowTicket', false);

    $this->getJson(apiUrl("brands/sxlan/plans?eventId={$scene['eventId']}"), $headers)->assertOk()
        ->assertJsonPath('data.0.id', $scene['plan']->id)
        ->assertJsonPath('data.0.places', 3)
        ->assertJsonPath('data.0.publishedAt', fn ($value) => $value !== null);
});

it('records a read that names people as a personal data read', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);

    $this->getJson(apiUrl("brands/sxlan/events/{$scene['eventId']}/unplaced-seat-claims"), $headers)->assertOk();
    $this->getJson(apiUrl("brands/sxlan/plans/{$scene['plan']->id}/occupancy"), $headers)->assertOk()
        ->assertJsonPath('data.places.'.$scene['places'][0]->id.'.state', 'free');
    $this->getJson(apiUrl("brands/sxlan/events/{$scene['eventId']}/seats"), $headers)->assertOk();

    expect(AuditLogEntry::query()->where('action', 'extensibility.api.personal-data-read')->count())->toBe(3);

    // A read that names nobody is not one.
    $this->getJson(apiUrl("brands/sxlan/events/{$scene['eventId']}/seat-stats"), $headers)->assertOk();
    expect(AuditLogEntry::query()->where('action', 'extensibility.api.personal-data-read')->count())->toBe(3);
});

it('offers the free places of a claim and of a seat, and the rows a row ticket may move to', function (): void {
    seatApiLedger();
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);
    seatApiPlace($scene['claim'], $scene['places'][0]);
    $booking = ResourceBooking::withoutBrandScope()->where('claim_id', $scene['claim']->id)->sole();
    seatingBooking($scene['places'][1], seatingWindow($scene['eventId'], $scene['brand']->id), (string) Str::ulid());

    $options = $this->getJson(apiUrl("brands/sxlan/seat-claims/{$scene['claim']->id}/place-options"), $headers)->assertOk();
    expect(collect($options->json('data.places'))->pluck('ref')->all())->toBe(['A-03'])
        ->and(collect($options->json('data.current'))->pluck('ref')->all())->toBe(['A-01']);

    $moves = $this->getJson(apiUrl("brands/sxlan/seat-bookings/{$booking->id}/move-options"), $headers)->assertOk();
    expect(collect($moves->json('data.places'))->pluck('ref')->all())->toBe(['A-03']);

    $row = seatingRowTicket($scene['brand'], seats: 4, people: 2);
    ['row' => $target] = seatingRowOfPlaces($row['plan'], $row['type'], 4, 'Reihe 2', prefix: 'B');

    $targets = $this->getJson(apiUrl("brands/sxlan/seat-claims/{$row['claim']->id}/row-targets"), $headers)->assertOk();
    expect(collect($targets->json('data.rows'))->pluck('id')->all())->toBe([$target->id]);
});

it('locates the places of a person and refuses more people than a desk asks about', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);
    $query = http_build_query(['users' => [(string) Str::ulid()]]);

    $this->getJson(apiUrl("brands/sxlan/events/{$scene['eventId']}/seats?{$query}"), $headers)->assertOk()
        ->assertJsonCount(1, 'data.users');

    $many = http_build_query(['users' => array_map(fn () => (string) Str::ulid(), range(1, 41))]);
    $this->getJson(apiUrl("brands/sxlan/events/{$scene['eventId']}/seats?{$many}"), $headers)->assertStatus(422);
});

// -- refusals ---------------------------------------------------------------

it('refuses every call to a token without the capability', function (): void {
    $scene = seatApiScene($this, ['resources.manage-resource-types']);
    $headers = apiHeaders($scene['secret']);
    $claim = $scene['claim']->id;
    $plan = $scene['plan']->id;
    $place = $scene['places'][0]->id;
    $ulid = (string) Str::ulid();

    foreach ([
        "events/{$scene['eventId']}/seat-stats", "events/{$scene['eventId']}/unplaced-seat-claims", "events/{$scene['eventId']}/seats",
        'plans', "plans/{$plan}/occupancy", "seat-claims/{$claim}/place-options", "seat-claims/{$claim}/row-targets", "seat-bookings/{$ulid}/move-options",
    ] as $path) {
        $this->getJson(apiUrl("brands/sxlan/{$path}"), $headers)->assertForbidden();
    }

    foreach ([
        ["seat-claims/{$claim}:place", ['assignments' => []]], ["seat-claims/{$claim}:move", ['seatRowId' => $ulid]],
        ["seat-claims/{$claim}:swap", ['firstAdmissionId' => $ulid, 'secondAdmissionId' => (string) Str::ulid()]],
        ["seat-bookings/{$ulid}:transfer", ['placeId' => $place]], ["plans/{$plan}:unpublish", []], ["plans/{$plan}/places/{$place}:reserve", []],
    ] as [$path, $body]) {
        $this->postJson(apiUrl("brands/sxlan/{$path}"), $body, $headers)->assertForbidden();
    }

    $this->putJson(apiUrl("brands/sxlan/seat-claims/{$claim}/group-name"), ['groupName' => 'x'], $headers)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/plans/{$plan}/venue"), ['venueId' => null], $headers)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/plans/{$plan}"), ['expectedVersion' => 1, 'document' => ['schema' => 'konventix.plan/v1', 'elements' => []]], $headers)->assertForbidden();
    $this->deleteJson(apiUrl("brands/sxlan/seat-bookings/{$ulid}"), [], $headers)->assertForbidden();
    $this->deleteJson(apiUrl("brands/sxlan/plans/{$plan}/places/{$place}/reservation"), [], $headers)->assertForbidden();

    expect(ResourceBooking::withoutBrandScope()->count())->toBe(0);
});

it('does not let a token release a seat without release-bookings', function (): void {
    $scene = seatApiScene($this, ['resources.view-resources', 'resources.book-on-behalf']);
    seatApiPlace($scene['claim'], $scene['places'][0]);
    $booking = ResourceBooking::withoutBrandScope()->where('claim_id', $scene['claim']->id)->sole();

    $this->deleteJson(apiUrl("brands/sxlan/seat-bookings/{$booking->id}"), [], apiHeaders($scene['secret']))->assertForbidden();

    expect($booking->refresh()->state)->toBe(BookingState::Confirmed);
});

it('answers 404 for another brand\'s event, claim, booking and plan, and changes nothing', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);
    $other = Brand::factory()->create(['operator_id' => $scene['brand']->operator_id, 'slug' => 'other']);
    seatApiEnter($other);
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $other->id);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = seatingPlan($eventId, ['published_at' => now()]);
    $place = seatingPlaceRow($plan, $type, 'Z-01');
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1);
    seatApiPlace($claim, $place);
    $booking = ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->sole();

    foreach (["events/{$eventId}/seat-stats", "events/{$eventId}/unplaced-seat-claims", "events/{$eventId}/seats", "plans/{$plan->id}/occupancy", "seat-claims/{$claim->id}/place-options", "seat-bookings/{$booking->id}/move-options"] as $path) {
        $this->getJson(apiUrl("brands/sxlan/{$path}"), $headers)->assertNotFound();
    }

    $this->postJson(apiUrl("brands/sxlan/seat-claims/{$claim->id}:place"), ['assignments' => []], $headers)->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/seat-bookings/{$booking->id}:transfer"), ['placeId' => $scene['places'][0]->id], $headers)->assertNotFound();
    $this->deleteJson(apiUrl("brands/sxlan/seat-bookings/{$booking->id}"), [], $headers)->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/plans/{$plan->id}:unpublish"), [], $headers)->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/plans/{$plan->id}/places/{$place->id}:reserve"), [], $headers)->assertNotFound();
    $this->deleteJson(apiUrl("brands/sxlan/plans/{$plan->id}/places/{$place->id}/reservation"), [], $headers)->assertNotFound();
    $this->putJson(apiUrl("brands/sxlan/plans/{$plan->id}/venue"), ['venueId' => null], $headers)->assertNotFound();

    expect($booking->refresh()->state)->toBe(BookingState::Confirmed)
        ->and($plan->refresh()->published_at)->not->toBeNull();

    // A place of the other brand is no target either: a refusal on `placeId`, not a seat to move onto.
    $mine = ResourceBooking::withoutBrandScope()->count();
    seatApiPlace($scene['claim'], $scene['places'][0]);
    $own = ResourceBooking::withoutBrandScope()->where('claim_id', $scene['claim']->id)->sole();
    $this->postJson(apiUrl("brands/sxlan/seat-bookings/{$own->id}:transfer"), ['placeId' => $place->id], $headers)
        ->assertStatus(422)->assertJsonPath('errors.placeId.0', fn ($message) => is_string($message));
    expect(ResourceBooking::withoutBrandScope()->count())->toBe($mine + 1);
});

// -- seat writes ------------------------------------------------------------

it('places a claim, moves a seat and gives it back, each audited as the token', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);
    [$a1, $a2, $a3] = $scene['places'];

    $placed = $this->postJson(apiUrl("brands/sxlan/seat-claims/{$scene['claim']->id}:place"), [
        'assignments' => [['admissionId' => null, 'placeId' => $a1->id], ['admissionId' => null, 'placeId' => $a2->id]],
    ], $headers)->assertOk()
        ->assertJsonPath('data.state', 'placed')
        ->assertJsonCount(2, 'data.seats');

    expect(seatApiHeld($scene['claim']))->toBe(['A-01', 'A-02']);
    $entry = AuditLogEntry::query()->where('action', 'resources.seat.assigned')->sole();
    expect($entry->actor_type)->toBe('api_token')
        ->and($entry->context['refs'])->toBe('A-01, A-02');

    $bookingId = collect($placed->json('data.seats'))->firstWhere('ref', 'A-02')['bookingId'];

    $this->postJson(apiUrl("brands/sxlan/seat-bookings/{$bookingId}:transfer"), ['placeId' => $a3->id], $headers)->assertOk();
    expect(seatApiHeld($scene['claim']))->toBe(['A-01', 'A-03'])
        ->and(AuditLogEntry::query()->where('action', 'resources.seat.reseated')->count())->toBe(1);

    $own = ResourceBooking::withoutBrandScope()->where('claim_id', $scene['claim']->id)->whereIn('state', BookingState::occupyingValues())->where('resource_id', $a1->id)->sole();
    $this->deleteJson(apiUrl("brands/sxlan/seat-bookings/{$own->id}"), [], $headers)->assertOk()->assertJsonCount(1, 'data.seats');

    expect(seatApiHeld($scene['claim']))->toBe(['A-03'])
        ->and(AuditLogEntry::query()->where('action', 'resources.seat.released')->count())->toBe(1)
        ->and($scene['claim']->refresh()->state)->toBe(ClaimState::Placed);
});

it('refuses a seat that is already taken on the same field as the console and leaves the claim alone', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);
    $other = seatingClaim($scene['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$scene['type']->id], 1);
    seatApiPlace($other, $scene['places'][0]);

    $this->postJson(apiUrl("brands/sxlan/seat-claims/{$scene['claim']->id}:place"), [
        'assignments' => [['admissionId' => null, 'placeId' => $scene['places'][0]->id], ['admissionId' => null, 'placeId' => $scene['places'][1]->id]],
    ], $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['placeIds']]);

    expect(seatApiHeld($scene['claim']))->toBe([])
        ->and($scene['claim']->refresh()->state)->toBe(ClaimState::Unplaced);

    // The same refusal for an organiser reservation holding the place.
    app(ReservePlaceForOperator::class)->handle($scene['places'][2], null);
    $this->postJson(apiUrl("brands/sxlan/seat-claims/{$scene['claim']->id}:place"), [
        'assignments' => [['admissionId' => null, 'placeId' => $scene['places'][1]->id], ['admissionId' => null, 'placeId' => $scene['places'][2]->id]],
    ], $headers)->assertStatus(422);
    expect(seatApiHeld($scene['claim']))->toBe([]);
});

it('keeps a dry run of a placement from writing or auditing anything', function (): void {
    $scene = seatApiScene($this);

    $this->postJson(apiUrl("brands/sxlan/seat-claims/{$scene['claim']->id}:place?dryRun=true"), [
        'assignments' => [['admissionId' => null, 'placeId' => $scene['places'][0]->id], ['admissionId' => null, 'placeId' => $scene['places'][1]->id]],
    ], apiHeaders($scene['secret']))->assertOk()->assertJsonCount(2, 'data.seats');

    expect(seatApiHeld($scene['claim']))->toBe([])
        ->and($scene['claim']->refresh()->state)->toBe(ClaimState::Unplaced)
        ->and(AuditLogEntry::query()->where('action', 'resources.seat.assigned')->count())->toBe(0);
});

it('still lets an organiser correct a closed event, as the console does', function (): void {
    $scene = seatApiScene($this);
    ResourceEventWindow_close($scene['eventId'], $scene['brand']->id);

    $this->postJson(apiUrl("brands/sxlan/seat-claims/{$scene['claim']->id}:place"), [
        'assignments' => [['admissionId' => null, 'placeId' => $scene['places'][0]->id], ['admissionId' => null, 'placeId' => $scene['places'][1]->id]],
    ], apiHeaders($scene['secret']))->assertOk();

    expect(seatApiHeld($scene['claim']))->toBe(['A-01', 'A-02']);
});

function ResourceEventWindow_close(string $eventId, string $brandId): void
{
    seatingWindow($eventId, $brandId)->forceFill(['concluded_at' => now()])->save();
}

it('moves a row ticket, tells the holders it unseats and audits the move, but not in a dry run', function (): void {
    seatApiLedger();
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);
    $row = seatingRowTicket($scene['brand'], seats: 4, people: 2);
    ['row' => $target] = seatingRowOfPlaces($row['plan'], $row['type'], 4, 'Reihe 2', prefix: 'B');

    $this->postJson(apiUrl("brands/sxlan/seat-claims/{$row['claim']->id}:move?dryRun=true"), ['seatRowId' => $target->id], $headers)->assertOk();
    expect(ResourceClaim::withoutBrandScope()->findOrFail($row['claim']->id)->seat_row_id)->toBe($row['row']->id)
        ->and(AuditLogEntry::query()->where('action', 'resources.seat.assigned')->count())->toBe(0);

    $this->postJson(apiUrl("brands/sxlan/seat-claims/{$row['claim']->id}:move"), ['seatRowId' => $target->id], $headers)->assertOk()
        ->assertJsonPath('data.seatRowId', $target->id)
        ->assertJsonCount(4, 'data.seats');

    expect(ResourceClaim::withoutBrandScope()->findOrFail($row['claim']->id)->seat_row_id)->toBe($target->id)
        ->and(AuditLogEntry::query()->where('action', 'resources.seat.assigned')->count())->toBe(1);

    $this->postJson(apiUrl("brands/sxlan/seat-claims/{$row['claim']->id}:move"), ['seatRowId' => (string) Str::ulid()], $headers)
        ->assertStatus(422)->assertJsonStructure(['errors' => ['seatRowId']]);
});

it('sets and clears a row ticket\'s group name and audits the organiser\'s edit', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);
    $row = seatingRowTicket($scene['brand'], seats: 4, people: 2);

    $this->putJson(apiUrl("brands/sxlan/seat-claims/{$row['claim']->id}/group-name"), ['groupName' => 'Team Rocket'], $headers)->assertOk()
        ->assertJsonPath('data.groupName', 'Team Rocket');
    expect(AuditLogEntry::query()->where('action', 'resources.group-name-set')->sole()->context)->not->toHaveKey('group_name');

    $this->putJson(apiUrl("brands/sxlan/seat-claims/{$row['claim']->id}/group-name"), ['groupName' => null], $headers)->assertOk()
        ->assertJsonPath('data.groupName', null);

    // A single-seat claim has no group name: the Action's refusal, as a 422.
    $this->putJson(apiUrl("brands/sxlan/seat-claims/{$scene['claim']->id}/group-name"), ['groupName' => 'x'], $headers)
        ->assertStatus(422)->assertJsonStructure(['errors' => ['groupName']]);
});

it('swaps the seats of two holders of a row ticket', function (): void {
    $scene = seatApiScene($this);
    $row = seatingRowTicket($scene['brand'], seats: 4, people: 2);
    [$first, $second] = $row['admissions'];
    foreach ([[$first, 'A-01'], [$second, 'A-03']] as [$admission, $ref]) {
        app(AssignPlaceToAdmission::class)->handle(
            ResourceClaim::withoutBrandScope()->findOrFail($row['claim']->id), $admission,
            collect($row['places'])->firstWhere('ref', $ref)->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, $admission->holder_user_id,
        );
    }

    $this->postJson(apiUrl("brands/sxlan/seat-claims/{$row['claim']->id}:swap"), ['firstAdmissionId' => $first->id, 'secondAdmissionId' => $second->id], apiHeaders($scene['secret']))->assertOk();

    expect(seatingRowBindings($row['claim']->id)['A-01'])->toBe($second->id)
        ->and(seatingRowBindings($row['claim']->id)['A-03'])->toBe($first->id);
});

// -- plan writes ------------------------------------------------------------

it('reserves a place for the organisers, refuses a taken one and releases the reservation', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);
    [$a1, $a2] = $scene['places'];

    $this->postJson(apiUrl("brands/sxlan/plans/{$scene['plan']->id}/places/{$a1->id}:reserve"), [], $headers)->assertCreated()
        ->assertJsonPath('data.ref', 'A-01');
    $this->postJson(apiUrl("brands/sxlan/plans/{$scene['plan']->id}/places/{$a1->id}:reserve"), [], $headers)
        ->assertStatus(422)->assertJsonStructure(['errors' => ['place']]);
    expect(AuditLogEntry::query()->where('action', 'resources.place-reserved')->count())->toBe(1);

    // No reservation there: a refusal, not a silent success.
    $this->deleteJson(apiUrl("brands/sxlan/plans/{$scene['plan']->id}/places/{$a2->id}/reservation"), [], $headers)->assertStatus(422);

    $this->deleteJson(apiUrl("brands/sxlan/plans/{$scene['plan']->id}/places/{$a1->id}/reservation"), [], $headers)->assertNoContent();
    expect(ResourceBooking::withoutBrandScope()->where('resource_id', $a1->id)->whereIn('state', BookingState::occupyingValues())->count())->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'resources.reservation-released')->count())->toBe(1);
});

it('unpublishes a plan and audits it; a dry run changes nothing', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);

    $this->postJson(apiUrl("brands/sxlan/plans/{$scene['plan']->id}:unpublish?dryRun=true"), [], $headers)->assertOk();
    expect($scene['plan']->refresh()->published_at)->not->toBeNull();

    $this->postJson(apiUrl("brands/sxlan/plans/{$scene['plan']->id}:unpublish"), [], $headers)->assertOk()->assertJsonPath('data.publishedAt', null);

    expect($scene['plan']->refresh()->published_at)->toBeNull()
        ->and(Resource::withoutBrandScope()->where('plan_id', $scene['plan']->id)->where('is_published', true)->count())->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'resources.plan-unpublished')->count())->toBe(1);
});

it('refuses a venue the event does not have', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);
    $venue = seatingVenue($scene['brand'], $scene['eventId'], 'Mensa', primary: true);

    $this->putJson(apiUrl("brands/sxlan/plans/{$scene['plan']->id}/venue"), ['venueId' => (string) Str::ulid()], $headers)->assertStatus(422)->assertJsonStructure(['errors' => ['venueId']]);
    $this->putJson(apiUrl("brands/sxlan/plans/{$scene['plan']->id}/venue"), ['venueId' => $venue], $headers)->assertOk()->assertJsonPath('data.venueId', $venue);
    $this->putJson(apiUrl("brands/sxlan/plans/{$scene['plan']->id}/venue"), ['venueId' => null], $headers)->assertOk()->assertJsonPath('data.venueId', null);

    expect(AuditLogEntry::query()->where('action', 'resources.plan-venue-changed')->count())->toBe(2);
});

it('saves a whole plan under its version, refuses a stale one and one that would drop an occupied place', function (): void {
    $scene = seatApiScene($this);
    $headers = apiHeaders($scene['secret']);
    ['plan' => $plan, 'places' => $places] = seatingPublishedPlan($scene['eventId'], $scene['type'], 3);
    $url = apiUrl("brands/sxlan/plans/{$plan->id}");

    seatApiPlace($scene['claim'], $places[0], $places[1]);
    $document = $this->getJson(apiUrl("brands/sxlan/plans/{$plan->id}/document"), $headers)->assertOk()->json();

    // Whatever the plan says now, saved back unchanged under its version: the version moves.
    $current = $plan->refresh()->version;
    $r = $this->putJson($url, ['expectedVersion' => $current, 'document' => $document], $headers);
    $r->assertOk()
        ->assertJsonPath('data.version', $current + 1);
    expect(AuditLogEntry::query()->where('action', 'resources.plan-saved')->count())->toBe(1);

    $this->putJson($url, ['expectedVersion' => $current, 'document' => $document], $headers)
        ->assertStatus(409)->assertJsonPath('code', 'http_409');

    // A dry run answers what a save would, and writes nothing.
    $this->putJson("{$url}?dryRun=true", ['expectedVersion' => $current + 1, 'document' => $document], $headers)->assertOk();
    expect($plan->refresh()->version)->toBe($current + 1);

    // Dropping a place somebody holds needs a release resolution.
    $without = $document;
    $without['elements'] = array_values(array_filter($document['elements'], fn (array $element): bool => $element['id'] !== $places[0]->id));

    $this->putJson($url, ['expectedVersion' => $current + 1, 'document' => $without], $headers)
        ->assertStatus(422)->assertJsonStructure(['errors' => ['conflicts']]);
    expect($plan->refresh()->version)->toBe($current + 1)
        ->and(seatApiHeld($scene['claim']))->toBe(['A-01', 'A-02']);
});
