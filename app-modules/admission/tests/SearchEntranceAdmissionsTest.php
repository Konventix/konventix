<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Actions\SearchEntranceAdmissions;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Platform\Models\Brand;

/*
 * Door search (spec §5.5, D-ENT-04): name, handle or ticket reference, the
 * device's own event and brand only, at most ten, never the query echoed.
 */

// Derivation: TicketReference::of() is the LAST eight characters of the
// admission id, upper-cased and grouped. This id ends in `ab12cd34`, so its
// reference is AB12-CD34.
const ENTRANCE_SEARCH_TARGET_ID = '01j8x3q4r5s6t7v8w9ab12cd34';

it('finds a ticket by its reference however the guest reads it out', function (string $typed): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $target = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau', overrides: ['id' => ENTRANCE_SEARCH_TARGET_ID]);
    entranceSearchTicket($lane['eventId'], 'Noise One');
    entranceSearchTicket($lane['eventId'], 'Noise Two');

    $results = app(SearchEntranceAdmissions::class)->handle($lane['device'], $typed);

    // Exactly the target: eight characters of a random ULID tail do not
    // collide with the two noise tickets.
    expect(entranceSearchIds($results))->toBe([$target->id])
        ->and($results[0]->ticketReference)->toBe('AB12-CD34');
})->with([
    'as printed' => ['AB12-CD34'],
    'lower case with dash' => ['ab12-cd34'],
    'no dash' => ['ab12cd34'],
    'spoken with a space' => ['ab12 cd34'],
    'upper case with a space' => ['AB12 CD34'],
    'padded and double-spaced' => ['  ab12   cd34  '],
    'mixed case' => ['Ab12-cD34'],
]);

it('finds a ticket by the part of its reference the guest remembers', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $target = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau', overrides: ['id' => ENTRANCE_SEARCH_TARGET_ID]);

    $results = app(SearchEntranceAdmissions::class)->handle($lane['device'], 'cd 34');

    // A partial fragment may in theory collide with a random id elsewhere;
    // only this event's tickets are searched and there is just the one.
    expect(entranceSearchIds($results))->toBe([$target->id]);
});

it('finds a ticket by display name and by handle, ignoring case', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $erika = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau', 'erika_fan');
    $other = entranceSearchTicket($lane['eventId'], 'Otto Normal', 'otto-n');
    $search = app(SearchEntranceAdmissions::class);

    expect(entranceSearchIds($search->handle($lane['device'], 'MUSTER')))->toBe([$erika->id])
        ->and(entranceSearchIds($search->handle($lane['device'], 'erika_fan')))->toBe([$erika->id])
        ->and(entranceSearchIds($search->handle($lane['device'], '@OTTO-N')))->toBe([$other->id]);
});

it('matches an underscore in a handle literally, not as a wildcard', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $literal = entranceSearchTicket($lane['eventId'], 'Ulla Underscore', 'mira_fan');
    entranceSearchTicket($lane['eventId'], 'Willa Wildcard', 'miraXfan');

    // Derivation: `_` is a single-character wildcard in LIKE; escaped, only
    // the handle that really contains an underscore matches.
    expect(entranceSearchIds(app(SearchEntranceAdmissions::class)->handle($lane['device'], 'mira_fan')))
        ->toBe([$literal->id]);
});

it('answers nothing for a query shorter than three characters', function (string $typed): void {
    $this->withBrand();
    $lane = entranceTestLane();
    entranceSearchTicket($lane['eventId'], 'Abel Abelson');

    expect(app(SearchEntranceAdmissions::class)->handle($lane['device'], $typed))->toBe([]);
})->with(['two letters' => ['ab'], 'two after trim' => ['  ab  '], 'handle sigil does not count' => ['@ab']]);

it('searches only the device event and the device brand', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $mine = entranceSearchTicket($lane['eventId'], 'Scope Sample');
    entranceSearchTicket((string) Str::ulid(), 'Scope Elsewhere');
    $foreign = entranceSearchTicket($lane['eventId'], 'Scope Foreign');
    entranceSearchMoveToBrand($foreign, Brand::factory()->create());

    expect(entranceSearchIds(app(SearchEntranceAdmissions::class)->handle($lane['device'], 'scope')))
        ->toBe([$mine->id]);
});

it('returns at most ten results', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    foreach (range(1, 12) as $n) {
        entranceSearchTicket($lane['eventId'], sprintf('Crowd Member %02d', $n));
    }

    // Derivation: twelve tickets match, LIMIT is ten, ordered by display name,
    // so the first ten are Crowd Member 01..10.
    $results = app(SearchEntranceAdmissions::class)->handle($lane['device'], 'crowd member');

    expect($results)->toHaveCount(10)
        ->and($results[0]->displayName)->toBe('Crowd Member 01')
        ->and($results[9]->displayName)->toBe('Crowd Member 10');
});

it('includes crew admissions and labels them with their role', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    $person = ticketPerson(['display_name' => 'Cora Crew', 'username' => 'cora-crew']);
    $crew = Admission::factory()->role('crew')->assigned($person->id)->create([
        'event_id' => $lane['eventId'],
        'registration_id' => null,
        'assignment_id' => (string) Str::ulid(),
    ]);
    $visitor = attendeeTicket($brand, $lane['eventId'], ticketPerson(['display_name' => 'Cora Visitor', 'username' => 'cora-v']), null, 'Weekend pass');

    $byId = collect(app(SearchEntranceAdmissions::class)->handle($lane['device'], 'cora'))->keyBy('admissionId');

    // Crew has no registration summary, so the label falls back to the role;
    // a visitor shows the ticket type of its registration.
    expect($byId->keys()->all())->toEqualCanonicalizing([$crew->id, $visitor->id])
        ->and($byId[$crew->id]->typeLabel)->toBe('crew')
        ->and($byId[$crew->id]->handle)->toBe('cora-crew')
        ->and($byId[$visitor->id]->typeLabel)->toBe('Weekend pass');
});

it('says whether a ticket is valid, whether it is inside, and what it still owes', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $profile = EntranceEventProfile::factory()->create([
        'event_id' => $lane['eventId'],
        'door_checks' => [['key' => '01wristband', 'label' => 'Wristband', 'scope' => 'first_entry']],
    ]);
    // The factory's calendar has today as its one day; check-ins are read on
    // the day that covers now, so they must carry it.
    $today = $profile->days[0]['day_id'];
    $student = [['key' => 'student', 'label' => 'Student ticket', 'verification' => 'document_at_door', 'document_hint' => 'Bring a valid student ID']];

    $fresh = entranceSearchTicket($lane['eventId'], 'Nora Doorguest', overrides: ['entry_conditions' => $student]);
    $inside = entranceSearchTicket($lane['eventId'], 'Ida Doorguest', overrides: ['entry_conditions' => $student]);
    $left = entranceSearchTicket($lane['eventId'], 'Lena Doorguest');
    $revoked = entranceSearchTicket($lane['eventId'], 'Rita Doorguest', overrides: ['entry_conditions' => $student, 'state' => 'revoked']);

    CheckIn::factory()->onDay($today)->create(['admission_id' => $inside->id, 'direction' => 'in', 'scanned_at' => now()->subMinutes(10)]);
    CheckIn::factory()->onDay($today)->create(['admission_id' => $left->id, 'direction' => 'in', 'scanned_at' => now()->subMinutes(20)]);
    CheckIn::factory()->onDay($today)->create(['admission_id' => $left->id, 'direction' => 'out', 'scanned_at' => now()->subMinutes(5)]);

    $byId = collect(app(SearchEntranceAdmissions::class)->handle($lane['device'], 'doorguest'))->keyBy('admissionId');

    // Nora: valid, outside, owes the type check and, as a first entry, the
    // wristband — type checks first, then event-wide ones.
    expect($byId[$fresh->id]->state)->toBe('valid')
        ->and($byId[$fresh->id]->inside)->toBeFalse()
        ->and(array_map(fn ($c) => [$c->key, $c->source], $byId[$fresh->id]->owedChecks))
        ->toBe([['student', 'type'], ['01wristband', 'event']])
        ->and($byId[$fresh->id]->owedChecks[0]->hint)->toBe('Bring a valid student ID');

    // Ida is inside: an IN is not on offer, so nothing is owed.
    expect($byId[$inside->id]->inside)->toBeTrue()
        ->and($byId[$inside->id]->owedChecks)->toBe([]);

    // Lena went in and out: outside now, and her first entry is behind her,
    // so the first_entry wristband is not owed again.
    expect($byId[$left->id]->inside)->toBeFalse()
        ->and($byId[$left->id]->owedChecks)->toBe([]);

    // Rita is revoked: the core would refuse her, so nothing is asked.
    expect($byId[$revoked->id]->state)->toBe('revoked')
        ->and($byId[$revoked->id]->owedChecks)->toBe([]);
});

it('asks nothing outside every event day, where the core refuses any check-in', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    EntranceEventProfile::factory()
        ->withDays([['day_id' => (string) Str::ulid(), 'date' => '2001-01-01', 'sequence' => 1, 'label' => 'Long ago', 'day_ends_at' => '03:00']])
        ->create([
            'event_id' => $lane['eventId'],
            'door_checks' => [['key' => '01wristband', 'label' => 'Wristband', 'scope' => 'every_entry']],
        ]);
    entranceSearchTicket($lane['eventId'], 'Tara Offday');

    $results = app(SearchEntranceAdmissions::class)->handle($lane['device'], 'offday');

    expect($results)->toHaveCount(1)
        ->and($results[0]->owedChecks)->toBe([]);
});

it('lists reference hits before name hits, even past the limit', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    foreach (range(1, 12) as $n) {
        entranceSearchTicket($lane['eventId'], sprintf('Zed Crowd %02d', $n));
    }

    // Derivation: the id ends in `zed0zed0`, so the reference ZED0-ZED0 matches
    // the query `zed0`; the twelve "Zed Crowd" names do not contain "zed0".
    // A name that does match sorts alphabetically first ("Aaron zed0"), yet
    // the reference hit must still come first.
    $target = entranceSearchTicket($lane['eventId'], 'Hit By Reference', overrides: ['id' => '01j8x3q4r5s6t7v8w9zed0zed0']);
    foreach (range(1, 12) as $n) {
        entranceSearchTicket($lane['eventId'], sprintf('Aaron zed0 %02d', $n));
    }

    $results = app(SearchEntranceAdmissions::class)->handle($lane['device'], 'zed0');

    expect($results)->toHaveCount(10)
        ->and($results[0]->admissionId)->toBe($target->id);
});

it('applies the reference only from four characters on', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $target = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau', overrides: ['id' => '01j8x3q4r5s6t7v8w9zzmaxzzz']);

    // Derivation: the reference is ZZMA-XZZZ, which contains MAX; `max` (3 characters)
    // is name/handle only and the name does not contain it, `maxz` (4) hits.
    $search = app(SearchEntranceAdmissions::class);

    expect($search->handle($lane['device'], 'max'))->toBe([])
        ->and(entranceSearchIds($search->handle($lane['device'], 'maxz')))->toBe([$target->id]);
});

it('finds an unassigned ticket by its reference and shows no name', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $target = Admission::factory()->create([
        'event_id' => $lane['eventId'],
        'holder_user_id' => null,
        'id' => '01j8x3q4r5s6t7v8w9ab12cd34',
    ]);

    $results = app(SearchEntranceAdmissions::class)->handle($lane['device'], 'ab12cd34');

    expect(entranceSearchIds($results))->toBe([$target->id])
        ->and($results[0]->displayName)->toBeNull()
        ->and($results[0]->handle)->toBeNull();
});

it('does not find another event\'s ticket by its reference', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    entranceSearchTicket((string) Str::ulid(), 'Elsewhere', overrides: ['id' => '01j8x3q4r5s6t7v8w9ab12cd34']);

    expect(app(SearchEntranceAdmissions::class)->handle($lane['device'], 'ab12cd34'))->toBe([]);
});
