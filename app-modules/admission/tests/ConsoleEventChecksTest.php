<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Actions\CheckInFromConsole;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Exceptions\ConsoleCheckInRefusedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Queries\TicketDetailQuery;
use Konventix\Admission\Support\OwedDoorChecks;

/**
 * The console asks the event-wide checks next to the ADR-0066 ones (#328,
 * spec §4.6, D-ENT-05, D-ENT-08): `first_entry` is worked out on the server,
 * answers are stored with `source: event`, and everything is refused before a
 * write when the answers do not match what is owed.
 */
const CONSOLE_EVENT_WRISTBAND = '01j0000000000000000wristb1';
const CONSOLE_EVENT_BAG = '01j0000000000000000000bag1';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

function consoleEventChecksAttach(string $eventId): void
{
    $profile = EntranceEventProfile::withoutBrandScope()->where('event_id', $eventId)->sole();
    $profile->door_checks = [
        ['key' => CONSOLE_EVENT_WRISTBAND, 'label' => 'Wristband handed out', 'scope' => 'first_entry'],
        ['key' => CONSOLE_EVENT_BAG, 'label' => 'Bag check', 'scope' => 'every_entry'],
    ];
    $profile->save();
}

it('refuses a check-in that leaves an owed event check unanswered, and writes nothing', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    consoleEventChecksAttach($event['eventId']);
    $admission = Admission::factory()->create(['event_id' => $event['eventId']]);

    $attempt = fn (array $answers) => app(CheckInFromConsole::class)
        ->handle($admission, $event['eventId'], (string) Str::ulid(), 'in', $answers);

    // Derivation: a fresh ticket owes both event checks; none or one answer is not enough.
    expect(fn () => $attempt([]))->toThrow(ConsoleCheckInRefusedException::class)
        ->and(fn () => $attempt([['key' => CONSOLE_EVENT_BAG, 'outcome' => 'confirmed']]))->toThrow(ConsoleCheckInRefusedException::class)
        ->and(CheckIn::query()->count())->toBe(0);
});

it('stores event answers with their source and keeps them out of AdmissionCheckedIn', function (): void {
    Event::fake([AdmissionCheckedIn::class]);
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    consoleEventChecksAttach($event['eventId']);
    $admission = Admission::factory()->create(['event_id' => $event['eventId']]);

    $row = app(CheckInFromConsole::class)->handle($admission, $event['eventId'], (string) Str::ulid(), 'in', [
        ['key' => CONSOLE_EVENT_WRISTBAND, 'outcome' => 'confirmed'],
        ['key' => CONSOLE_EVENT_BAG, 'outcome' => 'refused'],
    ]);

    // Derivation: both answers ride on the row, tagged as event answers (a
    // refusal still admits, as at the door); the contract event carries none
    // because it feeds Registration's ADR-0066 assertions. jsonb reorders keys.
    expect($row->result)->toBe(CheckInResult::Accepted)
        ->and($row->fresh()->conditions_checked)->toEqual([
            ['key' => CONSOLE_EVENT_WRISTBAND, 'source' => 'event', 'outcome' => 'confirmed'],
            ['key' => CONSOLE_EVENT_BAG, 'source' => 'event', 'outcome' => 'refused'],
        ]);
    Event::assertDispatched(AdmissionCheckedIn::class, fn (AdmissionCheckedIn $e): bool => $e->conditionsChecked === []);
});

it('owes the first_entry check on the first entry only, and the every_entry check each time', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    consoleEventChecksAttach($event['eventId']);
    $admission = Admission::factory()->create(['event_id' => $event['eventId']]);
    $actor = (string) Str::ulid();
    $console = app(CheckInFromConsole::class);

    $console->handle($admission, $event['eventId'], $actor, 'in', [
        ['key' => CONSOLE_EVENT_WRISTBAND, 'outcome' => 'confirmed'],
        ['key' => CONSOLE_EVENT_BAG, 'outcome' => 'confirmed'],
    ]);
    $console->handle($admission, $event['eventId'], $actor, 'out');

    // Back in: the wristband is on already, so answering it is an unknown check...
    expect(fn () => $console->handle($admission, $event['eventId'], $actor, 'in', [
        ['key' => CONSOLE_EVENT_WRISTBAND, 'outcome' => 'confirmed'],
        ['key' => CONSOLE_EVENT_BAG, 'outcome' => 'confirmed'],
    ]))->toThrow(ConsoleCheckInRefusedException::class);

    // ...and the bag check alone is exactly what is owed.
    $second = $console->handle($admission, $event['eventId'], $actor, 'in', [['key' => CONSOLE_EVENT_BAG, 'outcome' => 'confirmed']]);

    expect($second->result)->toBe(CheckInResult::Accepted)
        ->and($second->fresh()->conditions_checked)->toEqual([['key' => CONSOLE_EVENT_BAG, 'source' => 'event', 'outcome' => 'confirmed']]);
});

it('asks the ticket type checks and the event checks together, type answers without a source', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    consoleEventChecksAttach($event['eventId']);
    $admission = Admission::factory()->create([
        'event_id' => $event['eventId'],
        'entry_conditions' => [
            ['key' => 'student', 'label' => 'Student ticket', 'verification' => 'document_at_door', 'document_hint' => 'Bring a valid student ID'],
        ],
    ]);
    $console = app(CheckInFromConsole::class);
    $actor = (string) Str::ulid();

    // The student check alone leaves both event checks unanswered.
    expect(fn () => $console->handle($admission, $event['eventId'], $actor, 'in', [['key' => 'student', 'outcome' => 'confirmed']]))
        ->toThrow(ConsoleCheckInRefusedException::class);

    $row = $console->handle($admission, $event['eventId'], $actor, 'in', [
        ['key' => 'student', 'outcome' => 'confirmed'],
        ['key' => CONSOLE_EVENT_WRISTBAND, 'outcome' => 'confirmed'],
        ['key' => CONSOLE_EVENT_BAG, 'outcome' => 'confirmed'],
    ]);

    expect($row->fresh()->conditions_checked)->toEqual([
        ['key' => 'student', 'outcome' => 'confirmed'],
        ['key' => CONSOLE_EVENT_WRISTBAND, 'source' => 'event', 'outcome' => 'confirmed'],
        ['key' => CONSOLE_EVENT_BAG, 'source' => 'event', 'outcome' => 'confirmed'],
    ]);
});

it('lists the owed event checks on the attendee list with their source, and none for a guest who is in', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    consoleEventChecksAttach($event['eventId']);
    $fresh = attendeeTicket($brand, $event['eventId'], holder: ticketPerson(['display_name' => 'Anna Aal']));
    $inside = attendeeTicket($brand, $event['eventId'], holder: ticketPerson(['display_name' => 'Bea Bär']));
    app(CheckInFromConsole::class)->handle($inside, $event['eventId'], (string) Str::ulid(), 'in', [
        ['key' => CONSOLE_EVENT_WRISTBAND, 'outcome' => 'confirmed'],
        ['key' => CONSOLE_EVENT_BAG, 'outcome' => 'confirmed'],
    ]);
    [$operator, $admin] = attendeeConsoleOperator($brand);
    $url = "http://{$operator->admin_host}/admin/events/{$event['eventId']}/attendees";

    // Derivation: sorted by name, Anna (never in) owes both event checks;
    // Bea is already in, so she owes nothing until she is checked out.
    $this->actingAs($admin)
        ->get($url.'?sort=name')
        ->assertInertia(fn (Assert $page) => $page
            ->where('attendees.data.0.holderName', 'Anna Aal')
            ->where('attendees.data.0.owedDoorChecks', [
                ['key' => CONSOLE_EVENT_WRISTBAND, 'label' => 'Wristband handed out', 'documentHint' => null, 'source' => 'event'],
                ['key' => CONSOLE_EVENT_BAG, 'label' => 'Bag check', 'documentHint' => null, 'source' => 'event'],
            ])
            ->where('attendees.data.1.owedDoorChecks', []));
});

it('turns an answer to a check the ticket does not owe into a field error, over HTTP', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    consoleEventChecksAttach($event['eventId']);
    $admission = Admission::factory()->assigned(ticketPerson()->id)->create(['event_id' => $event['eventId']]);
    [$operator, $admin] = attendeeConsoleOperator($brand);

    $this->actingAs($admin)
        ->post(attendeeTicketUrl($operator, $admission->id, 'check-in'), ['conditions' => [
            ['key' => 'made-up', 'outcome' => 'confirmed'],
        ]])
        ->assertSessionHasErrors(['conditions.0.key']);

    expect(CheckIn::withoutBrandScope()->where('admission_id', $admission->id)->count())->toBe(0);

    $this->app->forgetScopedInstances();

    $this->actingAs($admin)
        ->post(attendeeTicketUrl($operator, $admission->id, 'check-in'), ['conditions' => [
            ['key' => CONSOLE_EVENT_WRISTBAND, 'outcome' => 'confirmed'],
            ['key' => CONSOLE_EVENT_BAG, 'outcome' => 'refused'],
        ]])
        ->assertSessionHasNoErrors();

    expect(CheckIn::withoutBrandScope()->where('admission_id', $admission->id)->count())->toBe(1);
});

it('never lets an event answer stand in for a ticket type check with the same key', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $admission = Admission::factory()->create([
        'event_id' => $event['eventId'],
        'entry_conditions' => [
            ['key' => 'student', 'label' => 'Student ticket', 'verification' => 'document_at_door', 'document_hint' => 'Bring a valid student ID'],
        ],
    ]);

    // Derivation: an accepted row whose only answer is an EVENT answer keyed
    // `student` says nothing about the ticket's own `student` condition.
    CheckIn::factory()->create([
        'admission_id' => $admission->id,
        'conditions_checked' => [['key' => 'student', 'source' => 'event', 'outcome' => 'confirmed']],
    ]);
    $typeAnswered = CheckIn::factory()->create([
        'admission_id' => Admission::factory()->create([
            'event_id' => $event['eventId'],
            'entry_conditions' => $admission->entry_conditions,
        ])->id,
        'conditions_checked' => [['key' => 'student', 'outcome' => 'confirmed']],
    ]);

    expect(array_column(OwedDoorChecks::for($admission, null), 'key'))->toBe(['student'])
        ->and(OwedDoorChecks::for(Admission::query()->findOrFail($typeAnswered->admission_id), null))->toBe([])
        ->and(app(TicketDetailQuery::class)->handle($admission, now(), false)->doorChecks[0]->outcome)->toBeNull();
});

it('refuses a check-in when a ticket condition and an event check share a key, and writes nothing', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $profile = EntranceEventProfile::withoutBrandScope()->where('event_id', $event['eventId'])->sole();
    $profile->door_checks = [['key' => 'student', 'label' => 'Event student check', 'scope' => 'every_entry']];
    $profile->save();
    $admission = Admission::factory()->create([
        'event_id' => $event['eventId'],
        'entry_conditions' => [
            ['key' => 'student', 'label' => 'Student ticket', 'verification' => 'document_at_door', 'document_hint' => null],
        ],
    ]);

    // Derivation: one answer per key cannot say which check it answers.
    expect(fn () => app(CheckInFromConsole::class)->handle($admission, $event['eventId'], (string) Str::ulid(), 'in', [
        ['key' => 'student', 'outcome' => 'confirmed'],
    ]))->toThrow(ConsoleCheckInRefusedException::class, 'share a key')
        ->and(CheckIn::query()->count())->toBe(0);
});
