<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Platform\Models\Brand;

function deviceCheckInUrl(string $admissionId, string $direction = 'in'): string
{
    return "/api/entrance/admissions/{$admissionId}/check-{$direction}";
}

const DEVICE_WRISTBAND = '01j0wristband';

/** @return list<array{key: string, label: string, verification: string, document_hint: string|null}> */
function deviceCheckInConditions(): array
{
    return [['key' => 'student', 'label' => 'Student ticket', 'verification' => 'document_at_door', 'document_hint' => null]];
}

function deviceCheckInOwe(string $eventId): void
{
    EntranceEventProfile::factory()->withDays([])->withDoorChecks([
        ['key' => DEVICE_WRISTBAND, 'label' => 'Wristband handed out', 'scope' => 'first_entry'],
    ])->create(['event_id' => $eventId]);
}

it('checks a searched guest in as an ordinary device row and answers the verdict', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    // Derivation: the ticket owes its own `student` document check and the
    // event's first-entry wristband, so exactly those two answers are due.
    deviceCheckInOwe($lane['eventId']);
    $admission = attendeeTicket($brand, $lane['eventId'], ticketPerson(['display_name' => 'Erika Musterfrau']), null, 'Weekend pass', overrides: ['entry_conditions' => deviceCheckInConditions()]);
    $scanId = (string) Str::uuid();
    // The name tag is resolved like on a scan (Task 3.3's `OperatorAttribution`):
    // the id is stored only for crew of this event.
    $crew = ticketPerson();
    app(IssueCrewAdmission::class)->handle('asg-device-1', $lane['eventId'], $brand->id, $crew->id, 'crew');
    $operatorId = $crew->id;
    Event::fake([AdmissionCheckedIn::class]);

    $this->postJson(deviceCheckInUrl($admission->id), [
        'client_scan_id' => $scanId,
        'scanned_at' => '2026-10-16T20:00:00+02:00',
        'operator_user_id' => $operatorId,
        // A ticket answer carries no source; an event answer says so.
        'conditions_checked' => [
            ['key' => 'student', 'outcome' => 'confirmed'],
            ['key' => '01j0wristband', 'outcome' => 'refused', 'source' => 'event'],
        ],
    ], entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJson([
            'clientScanId' => $scanId,
            'result' => 'accepted',
            'reasonCode' => null,
            'direction' => 'in',
            'admissionId' => $admission->id,
            'typeLabel' => 'Weekend pass',
            'duplicate' => false,
        ])
        ->assertJsonPath('ticketReference', strtoupper(substr($admission->id, -8, 4)).'-'.strtoupper(substr($admission->id, -4)));

    $row = CheckIn::query()->where('client_scan_id', $scanId)->sole();

    // The row is indistinguishable from a scanned one for everything that
    // reads it later (slice 5's undo judges device, direction and result).
    expect($row->device_id)->toBe($lane['device']->id)
        ->and($row->checkpoint_id)->toBe($lane['checkpoint']->id)
        ->and($row->direction)->toBe('in')
        ->and($row->result->value)->toBe('accepted')
        ->and($row->actor_user_id)->toBeNull()
        ->and($row->operator_user_id)->toBe($operatorId)
        ->and($row->scanned_at->toIso8601String())->toBe('2026-10-16T18:00:00+00:00')
        // `toEqual`: Postgres returns a jsonb object with its own key order.
        ->and($row->conditions_checked)->toEqual([
            ['key' => 'student', 'outcome' => 'confirmed'],
            ['key' => '01j0wristband', 'outcome' => 'refused', 'source' => 'event'],
        ]);

    Event::assertDispatched(AdmissionCheckedIn::class, fn (AdmissionCheckedIn $e): bool => $e->admissionId === $admission->id && $e->checkpointId === $lane['checkpoint']->id);
    expect(EntranceDeltaEntry::query()->where('admission_id', $admission->id)->where('kind', EntranceDeltaEntry::KIND_CHECKED_IN)->count())->toBe(1);
});

it('keeps the free-text name tag on the row', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');

    $this->postJson(deviceCheckInUrl($admission->id), [
        'client_scan_id' => 'search-1',
        'operator_label' => 'Kai (Tür 2)',
    ], entranceTestHeaders($lane['token']))->assertOk();

    $row = CheckIn::query()->where('client_scan_id', 'search-1')->sole();

    expect($row->operator_label)->toBe('Kai (Tür 2)')->and($row->operator_user_id)->toBeNull();
});

it('drops an operator id that is not crew of this event, and its label with it', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');

    $this->postJson(deviceCheckInUrl($admission->id), [
        'client_scan_id' => 'search-forged',
        'operator_user_id' => ticketPerson()->id,
        'operator_label' => 'Forged',
    ], entranceTestHeaders($lane['token']))->assertOk()->assertJsonPath('result', 'accepted');

    $row = CheckIn::query()->where('client_scan_id', 'search-forged')->sole();

    expect($row->operator_user_id)->toBeNull()->and($row->operator_label)->toBeNull();
});

it('is idempotent per client_scan_id and says so on the replay', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'replay-1'], $headers)
        ->assertOk()->assertJsonPath('duplicate', false);
    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'replay-1'], $headers)
        ->assertOk()->assertJsonPath('result', 'accepted')->assertJsonPath('duplicate', true);

    expect(CheckIn::query()->where('client_scan_id', 'replay-1')->count())->toBe(1);
});

it('writes a check-out when asked', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'in-1'], $headers)->assertOk();
    $this->postJson(deviceCheckInUrl($admission->id, 'out'), ['client_scan_id' => 'out-1'], $headers)
        ->assertOk()->assertJsonPath('direction', 'out')->assertJsonPath('result', 'accepted');

    expect(CheckIn::query()->where('client_scan_id', 'out-1')->sole()->direction)->toBe('out');
});

it('answers a rejected verdict, not an error, when the core refuses the ticket', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $revoked = entranceSearchTicket($lane['eventId'], 'Rita Revoked', overrides: ['state' => 'revoked']);

    $this->postJson(deviceCheckInUrl($revoked->id), ['client_scan_id' => 'refused-1'], entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('result', 'rejected')
        ->assertJsonPath('reasonCode', 'admission_not_valid');

    // Recorded like any refusal at the door, so the console Log shows it.
    expect(CheckIn::query()->where('client_scan_id', 'refused-1')->sole()->result->value)->toBe('rejected');
});

it('answers 404 for an admission of another event and writes nothing', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $elsewhere = entranceSearchTicket((string) Str::ulid(), 'Erika Elsewhere');

    $this->postJson(deviceCheckInUrl($elsewhere->id), ['client_scan_id' => 'foreign-event'], entranceTestHeaders($lane['token']))
        ->assertNotFound();
    $this->postJson(deviceCheckInUrl($elsewhere->id, 'out'), ['client_scan_id' => 'foreign-event-out'], entranceTestHeaders($lane['token']))
        ->assertNotFound();

    expect(CheckIn::query()->whereIn('client_scan_id', ['foreign-event', 'foreign-event-out'])->count())->toBe(0);
});

it('answers 404 for an admission of another brand and for an unknown id', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $foreign = entranceSearchTicket($lane['eventId'], 'Erika Foreign');
    entranceSearchMoveToBrand($foreign, Brand::factory()->create());
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson(deviceCheckInUrl($foreign->id), ['client_scan_id' => 'foreign-brand'], $headers)->assertNotFound();
    $this->postJson(deviceCheckInUrl((string) Str::ulid()), ['client_scan_id' => 'unknown'], $headers)->assertNotFound();

    expect(CheckIn::withoutGlobalScopes()->whereIn('client_scan_id', ['foreign-brand', 'unknown'])->count())->toBe(0);
});

it('validates the body', function (array $body): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');

    $this->postJson(deviceCheckInUrl($admission->id), $body, entranceTestHeaders($lane['token']))->assertUnprocessable();
})->with([
    'no scan id' => [[]],
    'scan id too long' => [['client_scan_id' => str_repeat('x', 65)]],
    'name tag too long' => [['client_scan_id' => 'a', 'operator_label' => str_repeat('x', 61)]],
    'unknown outcome' => [['client_scan_id' => 'a', 'conditions_checked' => [['key' => 'k', 'outcome' => 'maybe']]]],
    'source type is not accepted' => [['client_scan_id' => 'a', 'conditions_checked' => [['key' => 'k', 'outcome' => 'confirmed', 'source' => 'type']]]],
    'unknown source' => [['client_scan_id' => 'a', 'conditions_checked' => [['key' => 'k', 'outcome' => 'confirmed', 'source' => 'elsewhere']]]],
]);

it('refuses a request without a device token', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');

    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'x'])->assertUnauthorized();
});

it('refuses answers the ticket does not owe, unanswered checks and a wrong source, and writes nothing', function (array $answers): void {
    $this->withBrand();
    $lane = entranceTestLane();
    deviceCheckInOwe($lane['eventId']);
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau', overrides: ['entry_conditions' => deviceCheckInConditions()]);

    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'answers-bad', 'conditions_checked' => $answers], entranceTestHeaders($lane['token']))
        ->assertUnprocessable();

    expect(CheckIn::query()->where('client_scan_id', 'answers-bad')->count())->toBe(0);
})->with([
    // Derivation: the ticket owes `student` (type) and the wristband (event).
    'none at all' => [[]],
    'one missing' => [[['key' => 'student', 'outcome' => 'confirmed']]],
    'a key not owed' => [[['key' => 'student', 'outcome' => 'confirmed'], ['key' => DEVICE_WRISTBAND, 'outcome' => 'confirmed', 'source' => 'event'], ['key' => 'other', 'outcome' => 'confirmed']]],
    'event answer without its source' => [[['key' => 'student', 'outcome' => 'confirmed'], ['key' => DEVICE_WRISTBAND, 'outcome' => 'confirmed']]],
    'type answer claiming event' => [[['key' => 'student', 'outcome' => 'confirmed', 'source' => 'event'], ['key' => DEVICE_WRISTBAND, 'outcome' => 'confirmed', 'source' => 'event']]],
    'a key answered twice' => [[['key' => 'student', 'outcome' => 'confirmed'], ['key' => 'student', 'outcome' => 'refused'], ['key' => DEVICE_WRISTBAND, 'outcome' => 'confirmed', 'source' => 'event']]],
]);

it('stores no answers on a check-out and refuses any sent with it', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson(deviceCheckInUrl($admission->id, 'out'), ['client_scan_id' => 'out-answers', 'conditions_checked' => [['key' => 'student', 'outcome' => 'confirmed']]], $headers)
        ->assertUnprocessable();
    $this->postJson(deviceCheckInUrl($admission->id, 'out'), ['client_scan_id' => 'out-clean'], $headers)->assertOk();

    expect(CheckIn::query()->where('client_scan_id', 'out-clean')->sole()->conditions_checked)->toBeNull();
});

it('replays an answered check-in even though the first-entry check is no longer owed', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    deviceCheckInOwe($lane['eventId']);
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');
    $headers = entranceTestHeaders($lane['token']);
    $body = ['client_scan_id' => 'replay-answers', 'conditions_checked' => [['key' => DEVICE_WRISTBAND, 'outcome' => 'confirmed', 'source' => 'event']]];

    $this->postJson(deviceCheckInUrl($admission->id), $body, $headers)->assertOk()->assertJsonPath('duplicate', false);
    // Derivation: the wristband is first-entry only; after the first in it is not owed, yet the replay must answer the first verdict.
    $this->postJson(deviceCheckInUrl($admission->id), $body, $headers)->assertOk()->assertJsonPath('duplicate', true);

    expect(CheckIn::query()->where('client_scan_id', 'replay-answers')->count())->toBe(1);
});

it('names the check-in route in the entrance group so no-store applies', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');

    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'nostore'], entranceTestHeaders($lane['token']))
        ->assertOk()->assertHeader('Cache-Control');

    expect(route('entrance.admissions.check-in', ['admission' => 'x']))->toContain('/api/entrance/admissions/x/check-in')
        ->and(route('entrance.admissions.check-out', ['admission' => 'x']))->toContain('/check-out');
});

it('refuses a scan id already used for another admission, and writes nothing', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $first = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');
    $other = entranceSearchTicket($lane['eventId'], 'Otto Normal');
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson(deviceCheckInUrl($first->id), ['client_scan_id' => 'reused'], $headers)->assertOk();
    // Derivation: 'reused' belongs to $first; showing its green row for $other would be a false admit.
    $this->postJson(deviceCheckInUrl($other->id), ['client_scan_id' => 'reused'], $headers)->assertStatus(409);

    expect(CheckIn::query()->where('client_scan_id', 'reused')->count())->toBe(1)
        ->and(CheckIn::query()->where('admission_id', $other->id)->count())->toBe(0);
});

it('refuses a scan id already used for the other direction, and writes nothing', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'reused-dir'], $headers)->assertOk();
    $this->postJson(deviceCheckInUrl($admission->id, 'out'), ['client_scan_id' => 'reused-dir'], $headers)->assertStatus(409);

    expect(CheckIn::query()->where('admission_id', $admission->id)->count())->toBe(1);
});

it('answers the original verdict for a true replay with different answers and writes nothing', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    deviceCheckInOwe($lane['eventId']);
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'true-replay', 'conditions_checked' => [['key' => DEVICE_WRISTBAND, 'outcome' => 'confirmed', 'source' => 'event']]], $headers)->assertOk();
    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'true-replay', 'conditions_checked' => [['key' => DEVICE_WRISTBAND, 'outcome' => 'refused', 'source' => 'event']]], $headers)
        ->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('admissionId', $admission->id)->assertJsonPath('direction', 'in');

    expect(CheckIn::query()->where('client_scan_id', 'true-replay')->sole()->conditions_checked)->toEqual([
        ['key' => DEVICE_WRISTBAND, 'outcome' => 'confirmed', 'source' => 'event'],
    ]);
});

it('stores the event answers of a check-in on the row', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    deviceCheckInOwe($lane['eventId']);
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');

    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'event-answers', 'conditions_checked' => [['key' => DEVICE_WRISTBAND, 'outcome' => 'refused', 'source' => 'event']]], entranceTestHeaders($lane['token']))->assertOk();

    // Derivation: a refusal still admits (T-8) and is stored with its source.
    expect(CheckIn::query()->where('client_scan_id', 'event-answers')->sole()->conditions_checked)->toEqual([
        ['key' => DEVICE_WRISTBAND, 'outcome' => 'refused', 'source' => 'event'],
    ]);
});

it('throttles a device at 120 check-ins a minute', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau');
    $headers = entranceTestHeaders($lane['token']);

    foreach (range(1, 120) as $i) {
        $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => "burst-{$i}"], $headers)->assertOk();
    }

    $this->postJson(deviceCheckInUrl($admission->id), ['client_scan_id' => 'burst-121'], $headers)->assertStatus(429);
});
