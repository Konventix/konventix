<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\ConfirmResourceBooking;
use Konventix\Resources\Actions\HoldResourceBooking;
use Konventix\Resources\Actions\ReleaseResourceBooking;
use Konventix\Resources\Actions\SetRowGroupName;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Events\ResourceBookingConfirmed;
use Konventix\Resources\Events\ResourceBookingHeld;
use Konventix\Resources\Events\ResourceBookingReleased;
use Konventix\Resources\Events\ResourceBookingStanding;
use Konventix\Resources\Gdpr\ResourcesGdprHandler;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Support\BuildRowGroupForm;
use Konventix\Resources\Support\MySeatplanReader;
use Konventix\Resources\Support\PlanConsoleReader;
use Konventix\Resources\Support\SeatLocationReader;

/**
 * How a booked row reads in the console, on the buyer's page and in the
 * events other modules project (ADR-0090, D-RES-14, #615): the row, the group
 * name and the occupant — or "seat not picked" — on every place a row ticket
 * holds, the check-in desk's row, the group name's rules, and the row label on
 * the booking events.
 *
 * Admin-host requests resolve no brand, so every row is created before the
 * request (`.ai/rules/tests.md`). Helpers prefixed `rowConsole`.
 */
beforeEach(function (): void {
    Cache::store((string) config('cache.brand_store'))->flush();
});

const ROW_CONSOLE_VIEWER = ['platform.access-admin', 'resources.view-resources'];
const ROW_CONSOLE_DESK = ['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf'];

/**
 * A scene with a row of three places and a row ticket holding it; the
 * captain bought it, the mate holds a ticket and picked the first place.
 *
 * @return array<string, mixed>
 */
function rowConsoleScene(Brand $brand, ?string $groupName = 'Clan Alpha'): array
{
    $scene = rowDisplayScene($brand, places: 3);
    $captain = User::factory()->create(['name' => 'Carla Kapitän']);
    $mate = User::factory()->create(['name' => 'Max Mitspieler']);
    $other = User::factory()->create(['name' => 'Olga Ohneplatz']);

    foreach ([$captain, $mate, $other] as $person) {
        BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $person->getKey()]);
    }

    $take = rowDisplayTake($scene, groupName: $groupName, registrantId: (string) $captain->getKey());
    $mateTicket = seatingAdmission($take['registrationId'], $scene['eventId'], holderUserId: (string) $mate->getKey(), buyerUserId: (string) $captain->getKey());
    $take['bookings'][0]->forceFill(['admission_id' => $mateTicket->getKey()])->save();
    $otherTicket = seatingAdmission($take['registrationId'], $scene['eventId'], holderUserId: (string) $other->getKey(), buyerUserId: (string) $captain->getKey());

    return [...$scene, ...$take, 'brand' => $brand, 'captain' => $captain, 'mate' => $mate, 'other' => $other, 'mateTicket' => $mateTicket, 'otherTicket' => $otherTicket];
}

it('shows the row, the group and the occupant on a picked place, and the row alone on an unpicked one', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleScene($brand);

    $occupancy = app(PlanConsoleReader::class)->occupancy($scene['plan'], false);
    $picked = $occupancy->places[$scene['places'][0]->getKey()];
    $unpicked = $occupancy->places[$scene['places'][1]->getKey()];

    expect($picked->holderName)->toBe('Max Mitspieler')
        ->and($picked->seatRow?->toArray())->toBe([
            'id' => $scene['row']->id,
            'label' => 'Reihe 3',
            'groupName' => 'Clan Alpha',
            'claimId' => $scene['claim']->id,
            'picked' => true,
            'canEditGroupName' => false,
        ])
        // The buyer bought the row, not this seat: nobody is named on it.
        ->and($unpicked->holderName)->toBeNull()
        ->and($unpicked->seatRow?->picked)->toBeFalse()
        ->and($unpicked->seatRow?->groupName)->toBe('Clan Alpha')
        ->and($unpicked->bookingId)->not->toBeNull();
});

it('leaves a single ticket\'s place as it was: the registrant is named, no row', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2);
    $person = User::factory()->create(['name' => 'Berta Beispiel']);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $person->getKey()]);
    $claim = seatingClaim($scene['eventId'], (string) Str::ulid(), (string) $person->getKey(), [$scene['type']->id]);
    seatingBooking($scene['places'][0], $scene['window'], (string) $claim->registration_id, $claim);

    $place = app(PlanConsoleReader::class)->occupancy($scene['plan'], false)->places[$scene['places'][0]->getKey()];

    expect($place->holderName)->toBe('Berta Beispiel')
        ->and($place->seatRow)->toBeNull();
});

it('offers the group name field only to a viewer with book-on-behalf', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleScene($brand);

    $without = app(PlanConsoleReader::class)->occupancy($scene['plan'], false)->places[$scene['places'][1]->getKey()];
    $with = app(PlanConsoleReader::class)->occupancy($scene['plan'], false, mayEditGroupNames: true)->places[$scene['places'][1]->getKey()];

    expect($without->seatRow?->canEditGroupName)->toBeFalse()
        ->and($with->seatRow?->canEditGroupName)->toBeTrue();
});

it('serves the row data in the console\'s occupancy poll to view-resources', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleScene($brand);
    [, $viewer] = seatingOperator(ROW_CONSOLE_VIEWER);

    $this->actingAs($viewer)
        ->getJson("http://admin.seating.test/admin/seating/plans/{$scene['plan']->getKey()}/occupancy")
        ->assertOk()
        ->assertJsonPath('places.'.$scene['places'][1]->getKey().'.seatRow.label', 'Reihe 3')
        ->assertJsonPath('places.'.$scene['places'][1]->getKey().'.seatRow.groupName', 'Clan Alpha')
        ->assertJsonPath('places.'.$scene['places'][1]->getKey().'.seatRow.picked', false)
        ->assertJsonPath('places.'.$scene['places'][1]->getKey().'.seatRow.canEditGroupName', false)
        ->assertJsonPath('places.'.$scene['places'][1]->getKey().'.holderName', null)
        ->assertJsonPath('places.'.$scene['places'][0]->getKey().'.holderName', 'Max Mitspieler');
});

it('tells the poll of a desk with book-on-behalf that the group name may be edited', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleScene($brand);
    [, $desk] = seatingOperator(ROW_CONSOLE_DESK);

    $this->actingAs($desk)
        ->getJson("http://admin.seating.test/admin/seating/plans/{$scene['plan']->getKey()}/occupancy")
        ->assertOk()
        ->assertJsonPath('places.'.$scene['places'][1]->getKey().'.seatRow.canEditGroupName', true);
});

it('says "Reihe 3, place picked" for a ticket with a seat and the row alone, with every place of it, for a ticket without', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleScene($brand);
    $bookings = ResourceBooking::withoutBrandScope()->whereIn('claim_id', [$scene['claim']->id]);
    $reader = app(SeatLocationReader::class);

    [$picked, $unpicked] = $reader->ofAdmissions($bookings, $scene['brand']->getKey(), $scene['eventId'], [$scene['mateTicket']->id, $scene['otherTicket']->id]);
    $ids = rowDisplayIds($scene);
    sort($ids);

    expect($picked->places)->toHaveCount(1)
        ->and($picked->places[0]->id)->toBe($scene['places'][0]->getKey())
        ->and($picked->row?->label)->toBe('Reihe 3')
        ->and($picked->row?->placeIds)->toBe($ids)
        // The unpicked ticket sits in the row — not at the row's other places.
        ->and($unpicked->places)->toBe([])
        ->and($unpicked->fromRegistration)->toBeFalse()
        ->and($unpicked->row?->label)->toBe('Reihe 3')
        ->and($unpicked->row?->placeIds)->toBe($ids);
});

it('does not name the unbound places of a row ticket as the buyer\'s seats, and puts an unpicked holder in the row', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleScene($brand);
    $bookings = ResourceBooking::withoutBrandScope()->whereIn('claim_id', [$scene['claim']->id]);
    $reader = app(SeatLocationReader::class);

    [$captain, $mate, $other] = $reader->ofUsers($bookings, $scene['brand']->getKey(), $scene['eventId'], [(string) $scene['captain']->getKey(), (string) $scene['mate']->getKey(), (string) $scene['other']->getKey()]);

    expect($captain->places)->toBe([])
        ->and($captain->row)->toBeNull()
        ->and($mate->places)->toHaveCount(1)
        ->and($mate->row?->label)->toBe('Reihe 3')
        ->and($other->places)->toBe([])
        ->and($other->row?->label)->toBe('Reihe 3');
});

it('keeps the row out of a plain registration\'s answer', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2);
    $person = User::factory()->create();
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($scene['eventId'], $registrationId, (string) $person->getKey(), [$scene['type']->id], 2);
    $ticket = seatingAdmission($registrationId, $scene['eventId'], holderUserId: null, buyerUserId: (string) $person->getKey());
    seatingBooking($scene['places'][0], $scene['window'], $registrationId, $claim);

    $answer = app(SeatLocationReader::class)->ofAdmissions(
        ResourceBooking::withoutBrandScope()->whereIn('claim_id', [$claim->id]),
        $brand->getKey(),
        $scene['eventId'],
        [$ticket->id],
    )[0];

    // Unchanged from before rows: the registration's unbound place, said as such.
    expect($answer->fromRegistration)->toBeTrue()
        ->and($answer->places)->toHaveCount(1)
        ->and($answer->row)->toBeNull();
});

it('keeps the viewer\'s own seats to the places bound to their tickets, and gives them the whole row beside', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleScene($brand);
    $this->actingAs($scene['mate']);

    $mine = app(MySeatplanReader::class)->forPlan($scene['plan']);

    $ids = rowDisplayIds($scene);
    sort($ids);

    expect($mine->placeIds)->toBe([$scene['places'][0]->getKey()])
        ->and($mine->rowPlaceIds)->toBe($ids);
});

it('gives the buyer the row and no seat of their own until a ticket of theirs is seated', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleScene($brand);
    $this->actingAs($scene['captain']);

    $mine = app(MySeatplanReader::class)->forPlan($scene['plan']);
    $ids = rowDisplayIds($scene);
    sort($ids);

    // The captain manages every ticket of the group: the mate's bound place counts as theirs to manage.
    expect($mine->rowPlaceIds)->toBe($ids)
        ->and($mine->placeIds)->toBe([$scene['places'][0]->getKey()]);
});

it('gives a stranger no row', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleScene($brand);
    $this->actingAs(User::factory()->create());

    $mine = app(MySeatplanReader::class)->forPlan($scene['plan']);

    expect($mine->placeIds)->toBe([])
        ->and($mine->rowPlaceIds)->toBe([]);
});

// --- the group name -----------------------------------------------------------------

/** @return array{claim: ResourceClaim, user: User} */
function rowConsoleBuyer(Brand $brand, ?string $groupName = null): array
{
    $scene = rowDisplayScene($brand, places: 2);
    $buyer = User::factory()->create();
    $take = rowDisplayTake($scene, groupName: $groupName, registrantId: (string) $buyer->getKey());

    return [...$scene, ...$take, 'user' => $buyer];
}

function rowConsoleSet(object $test, array $scene, ?string $name, string $actor = 'registrant'): ResourceClaim
{
    return app(SetRowGroupName::class)->handle($scene['claim'], $name, $actor, $scene['registrantId']);
}

it('lets the buyer name, rename and clear the group, trimmed', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand);

    expect(rowConsoleSet($this, $scene, '  Clan Alpha  ')->group_name)->toBe('Clan Alpha')
        ->and(rowConsoleSet($this, $scene, 'Team Bravo')->group_name)->toBe('Team Bravo')
        ->and(rowConsoleSet($this, $scene, '   ')->group_name)->toBeNull()
        ->and(rowConsoleSet($this, $scene, 'Clan ÄÖÜ 🎮')->group_name)->toBe('Clan ÄÖÜ 🎮')
        ->and(rowConsoleSet($this, $scene, null)->group_name)->toBeNull();
});

it('accepts forty characters and refuses forty-one, counting characters and not bytes', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand);

    expect(rowConsoleSet($this, $scene, str_repeat('ä', 40))->group_name)->toBe(str_repeat('ä', 40));

    $failure = seatingRefusal(fn () => rowConsoleSet($this, $scene, str_repeat('a', 41)));

    expect($failure)->toHaveKey('groupName')
        ->and($scene['claim']->refresh()->group_name)->toBe(str_repeat('ä', 40));
});

it('refuses control characters, line breaks, tabs and the invisible format characters', function (string $name): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand);

    $failure = seatingRefusal(fn () => rowConsoleSet($this, $scene, $name));

    expect($failure)->toHaveKey('groupName')
        ->and($scene['claim']->refresh()->group_name)->toBeNull();
})->with([
    'line break' => ["Clan\nAlpha"],
    'carriage return' => ["Clan\rAlpha"],
    'tab' => ["Clan\tAlpha"],
    'nul' => ["Clan\0Alpha"],
    'escape' => ["Clan\x1BAlpha"],
    'right-to-left override' => ["Clan \u{202E}Alpha"],
    'zero-width space' => ["Cl\u{200B}an"],
    'line separator' => ["Clan\u{2028}Alpha"],
    'invalid utf-8' => ["Clan \xC3\x28"],
]);

it('puts no word filter in the way: any plain text within the length is the group\'s', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand);

    expect(rowConsoleSet($this, $scene, 'Damn Clan <b>1</b>')->group_name)->toBe('Damn Clan <b>1</b>');
});

it('closes the buyer\'s window when the event starts, and leaves the organiser\'s open', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand);
    rowConsoleSet($this, $scene, 'Before');

    ResourceEventWindow::withoutBrandScope()->where('event_id', $scene['eventId'])->update(['starts_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);

    $failure = seatingRefusal(fn () => rowConsoleSet($this, $scene, 'After'));
    $byOrganiser = rowConsoleSet($this, $scene, 'Moderated', SetRowGroupName::ACTOR_OPERATOR);

    expect($failure)->toHaveKey('groupName')
        ->and($byOrganiser->group_name)->toBe('Moderated');

    rowConsoleSet($this, $scene, null, SetRowGroupName::ACTOR_OPERATOR);

    expect($scene['claim']->refresh()->group_name)->toBeNull();
});

it('refuses a claim that is not a row ticket\'s and one that was released', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2);
    $single = seatingClaim($scene['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$scene['type']->id]);

    expect(seatingRefusal(fn () => app(SetRowGroupName::class)->handle($single, 'Clan', SetRowGroupName::ACTOR_REGISTRANT, (string) $single->registrant_user_id)))->toHaveKey('groupName');

    $take = rowDisplayTake($scene, registrantId: (string) Str::ulid());
    $take['claim']->forceFill(['state' => ClaimState::Released])->save();

    expect(seatingRefusal(fn () => app(SetRowGroupName::class)->handle($take['claim'], 'Clan', SetRowGroupName::ACTOR_REGISTRANT, $take['registrantId'])))->toHaveKey('groupName');
});

it('is the registrant\'s or a desk\'s, nobody else\'s', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand);

    resourcesAssertDenied(SetRowGroupName::class, $scene['claim'], 'Clan', SetRowGroupName::ACTOR_REGISTRANT, (string) Str::ulid());

    // A person without book-on-behalf cannot act as an organiser, and one cannot act as another person.
    $stranger = User::factory()->create();
    $this->actingAs($stranger);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(SetRowGroupName::class, $scene['claim'], 'Clan', SetRowGroupName::ACTOR_OPERATOR, (string) $stranger->getKey()))
        ->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(SetRowGroupName::class, $scene['claim'], 'Clan', SetRowGroupName::ACTOR_REGISTRANT, (string) $stranger->getKey()))
        ->toThrow(AuthorizationDenied::class);

    // The registrant, as themselves.
    $this->actingAs($scene['user']);
    $dispatcher->dispatch(SetRowGroupName::class, $scene['claim'], 'Clan', SetRowGroupName::ACTOR_REGISTRANT, (string) $scene['user']->getKey());

    expect($scene['claim']->refresh()->group_name)->toBe('Clan');
});

it('lets the buyer set it from their page, answers a stranger 404 and keeps the form field to the rules', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand, 'Clan Alpha');
    $url = '/my/registrations/'.$scene['registrationId'].'/seat/group-name';

    $this->actingAs($scene['user'])->put($url, ['groupName' => 'Team Bravo'])->assertRedirect();
    expect($scene['claim']->refresh()->group_name)->toBe('Team Bravo');

    $this->actingAs($scene['user'])->put($url, ['groupName' => str_repeat('x', 41)])->assertSessionHasErrors('groupName');
    $this->actingAs($scene['user'])->put($url, ['groupName' => ''])->assertRedirect();
    expect($scene['claim']->refresh()->group_name)->toBeNull();

    $this->actingAs(User::factory()->create())->put($url, ['groupName' => 'Mine now'])->assertNotFound();
    expect($scene['claim']->refresh()->group_name)->toBeNull();
});

it('lets an organiser with book-on-behalf edit or clear it from the console, and no one else', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand, 'Clan Alpha');
    [, $desk] = seatingOperator(ROW_CONSOLE_DESK);
    $url = "http://admin.seating.test/admin/seating/claims/{$scene['claim']->id}/group-name";

    $this->actingAs($desk)->put($url, ['groupName' => 'Moderated'])->assertRedirect();
    expect($scene['claim']->refresh()->group_name)->toBe('Moderated');

    $this->actingAs($desk)->put($url, ['groupName' => null])->assertRedirect();
    expect($scene['claim']->refresh()->group_name)->toBeNull();

    $this->actingAs($desk)->put($url, ['groupName' => str_repeat('x', 41)])->assertSessionHasErrors('groupName');
});

it('refuses the console endpoint without book-on-behalf', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand, 'Clan Alpha');
    [, $viewer] = seatingOperator(ROW_CONSOLE_VIEWER);

    $this->actingAs($viewer)
        ->put("http://admin.seating.test/admin/seating/claims/{$scene['claim']->id}/group-name", ['groupName' => 'Mine'])
        ->assertForbidden();

    expect($scene['claim']->refresh()->group_name)->toBe('Clan Alpha');
});

it('hands the buyer\'s page its field only for their own row ticket, and closes it when the event starts', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand, 'Clan Alpha');
    $this->actingAs($scene['user']);

    $form = app(BuildRowGroupForm::class)->handle($scene['registrationId']);

    expect($form?->toArray())->toBe([
        'registrationId' => $scene['registrationId'],
        'groupName' => 'Clan Alpha',
        'rowLabel' => 'Reihe 3',
        'canEdit' => true,
        'maxLength' => 40,
    ]);

    ResourceEventWindow::withoutBrandScope()->where('event_id', $scene['eventId'])->update(['starts_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);

    expect(app(BuildRowGroupForm::class)->handle($scene['registrationId'])?->canEdit)->toBeFalse();

    $this->actingAs(User::factory()->create());

    expect(app(BuildRowGroupForm::class)->handle($scene['registrationId']))->toBeNull();
});

it('hands a single ticket\'s registration no group field', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatPickScene($brand);
    $this->actingAs($scene['user']);

    expect(app(BuildRowGroupForm::class)->handle($scene['registrationId']))->toBeNull();
});

it('exports the group name with the claim and clears it, with the registrant, on erasure', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand, 'Clan Alpha');
    $subject = SubjectRef::forUser((string) $scene['user']->getKey());
    $handler = app(ResourcesGdprHandler::class);

    expect($handler->exportFor($subject)['claims'][0]['group_name'])->toBe('Clan Alpha');

    $handler->delete($subject, DeletionMode::Anonymize);

    expect($scene['claim']->refresh()->group_name)->toBeNull()
        ->and($scene['claim']->registrant_user_id)->toBeNull();
});

it('drops the cached public answer when the registrant is erased, so the name leaves the plan at once', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowConsoleBuyer($brand, 'Clan Alpha');
    rowDisplayNames($scene, $brand, true);
    $subject = SubjectRef::forUser((string) $scene['user']->getKey());

    expect(rowDisplayOccupancy($this, $scene)['rowBlocks'][0]['groupName'])->toBe('Clan Alpha');

    app(ResourcesGdprHandler::class)->delete($subject, DeletionMode::Anonymize);

    expect(rowDisplayOccupancy($this, $scene)['rowBlocks'][0]['groupName'])->toBeNull();
});

// --- the events -------------------------------------------------------------------

it('carries the row and its label on the hold, the confirmation and the release of a row place', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2, label: 'Reihe 3');
    Event::fake([ResourceBookingHeld::class, ResourceBookingConfirmed::class, ResourceBookingReleased::class]);

    $booking = app(HoldResourceBooking::class)->handle(
        $scene['places'][0],
        ResourceBooking::HOLDER_REGISTRATION,
        (string) Str::ulid(),
        $scene['window']->starts_at,
        $scene['window']->ends_at,
        registrationId: (string) Str::ulid(),
    );
    app(ConfirmResourceBooking::class)->handle($booking);
    app(ReleaseResourceBooking::class)->handle($booking->refresh(), BookingState::Released, 'test');

    foreach ([ResourceBookingHeld::class, ResourceBookingConfirmed::class, ResourceBookingReleased::class] as $class) {
        Event::assertDispatched($class, fn (object $event): bool => $event->seatRowId === $scene['row']->id && $event->seatRowLabel === 'Reihe 3');
    }
});

it('leaves the row off the events of a place in no row', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    Event::fake([ResourceBookingConfirmed::class]);
    $window = seatingWindow($scene['eventId'], $brand->getKey());

    $booking = app(HoldResourceBooking::class)->handle($scene['places'][0], ResourceBooking::HOLDER_REGISTRATION, (string) Str::ulid(), $window->starts_at, $window->ends_at, registrationId: (string) Str::ulid());
    app(ConfirmResourceBooking::class)->handle($booking);

    Event::assertDispatched(ResourceBookingConfirmed::class, fn (ResourceBookingConfirmed $event): bool => $event->seatRowId === null && $event->seatRowLabel === null);
});

it('replays the row on a standing booking, a dissolved row\'s label included', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2, label: 'Reihe 3');
    rowDisplayTake($scene);
    Event::fake([ResourceBookingStanding::class]);

    $this->artisan('resources:replay-seats', ['--event' => $scene['eventId']])->assertSuccessful();

    Event::assertDispatchedTimes(ResourceBookingStanding::class, 2);
    Event::assertDispatched(ResourceBookingStanding::class, fn (ResourceBookingStanding $event): bool => $event->seatRowId === $scene['row']->id && $event->seatRowLabel === 'Reihe 3');

    // The row is dissolved after the booking: the history still names it.
    SeatRow::query()->whereKey($scene['row']->id)->delete();

    $this->artisan('resources:replay-seats', ['--event' => $scene['eventId']])->assertSuccessful();

    Event::assertDispatched(ResourceBookingStanding::class, fn (ResourceBookingStanding $event): bool => $event->seatRowLabel === 'Reihe 3');
});
