<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Support\EventCrew;
use Konventix\Admission\Support\OwedChecks;
use Konventix\Admission\Support\OwedEventChecks;
use Konventix\Platform\Models\Brand;

const OWED_EVENT_WRISTBAND = '01j0000000000000000wristb1';
const OWED_EVENT_BAG = '01j0000000000000000000bag1';

/**
 * @return list<array{key: string, label: string, scope: string}>
 */
function owedEventList(): array
{
    return [
        ['key' => OWED_EVENT_WRISTBAND, 'label' => 'Wristband handed out', 'scope' => 'first_entry'],
        ['key' => OWED_EVENT_BAG, 'label' => 'Bag check', 'scope' => 'every_entry'],
    ];
}

/**
 * @return list<string>
 */
function owedEventKeys(Admission $admission): array
{
    return array_map(
        static fn (EventDoorCheckData $check): string => $check->key,
        OwedEventChecks::for($admission->brand_id, $admission->event_id, $admission->id),
    );
}

it('owes a first_entry check only until the admission has a standing entry, and an every_entry check always', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    EntranceEventProfile::factory()->withDoorChecks(owedEventList())->create(['event_id' => $eventId]);
    $admission = Admission::factory()->create(['event_id' => $eventId]);

    // Derivation: nothing recorded yet, so both checks are owed, in list order.
    expect(owedEventKeys($admission))->toBe([OWED_EVENT_WRISTBAND, OWED_EVENT_BAG]);

    // A rejected `in` is not an entry.
    CheckIn::factory()->rejected('reentry_not_permitted')->create(['admission_id' => $admission->id, 'direction' => 'in']);
    expect(owedEventKeys($admission))->toBe([OWED_EVENT_WRISTBAND, OWED_EVENT_BAG]);

    // The first accepted `in` uses up the first_entry check.
    CheckIn::factory()->create(['admission_id' => $admission->id, 'direction' => 'in']);
    expect(owedEventKeys($admission))->toBe([OWED_EVENT_BAG]);

    // Leaving and coming back: the wristband is still on, the bag is checked again.
    CheckIn::factory()->create(['admission_id' => $admission->id, 'direction' => 'out']);
    expect(owedEventKeys($admission))->toBe([OWED_EVENT_BAG]);
});

it('owes nothing on an event without a profile or without checks', function (): void {
    $this->withBrand();
    $bare = Admission::factory()->create(['event_id' => (string) Str::ulid()]);
    $eventId = (string) Str::ulid();
    EntranceEventProfile::factory()->create(['event_id' => $eventId]);
    $empty = Admission::factory()->create(['event_id' => $eventId]);

    expect(OwedEventChecks::for($bare->brand_id, $bare->event_id, $bare->id))->toBe([])
        ->and(OwedEventChecks::for($empty->brand_id, $eventId, $empty->id))->toBe([]);
});

it('answers a page of admissions at once, keyed by admission', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    EntranceEventProfile::factory()->withDoorChecks(owedEventList())->create(['event_id' => $eventId]);
    $fresh = Admission::factory()->create(['event_id' => $eventId]);
    $entered = Admission::factory()->create(['event_id' => $eventId]);
    CheckIn::factory()->create(['admission_id' => $entered->id, 'direction' => 'in']);

    $result = OwedEventChecks::forMany($fresh->brand_id, $eventId, [$fresh->id, $entered->id]);

    // Derivation: the fresh ticket owes both, the one that entered owes the bag only.
    expect(array_keys($result))->toBe([$fresh->id, $entered->id])
        ->and(array_map(fn (EventDoorCheckData $c): string => $c->key, $result[$fresh->id]))->toBe([OWED_EVENT_WRISTBAND, OWED_EVENT_BAG])
        ->and(array_map(fn (EventDoorCheckData $c): string => $c->key, $result[$entered->id]))->toBe([OWED_EVENT_BAG]);
});

it('merges the ADR-0066 checks and the event checks for the console, type first', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    EntranceEventProfile::factory()->withDoorChecks(owedEventList())->create(['event_id' => $eventId]);
    $admission = Admission::factory()->create([
        'event_id' => $eventId,
        'entry_conditions' => [
            ['key' => 'student', 'label' => 'Student ticket', 'verification' => 'document_at_door', 'document_hint' => 'Bring a valid student ID'],
            ['key' => 'press', 'label' => 'Press pass', 'verification' => 'operator_checked', 'document_hint' => null],
        ],
    ]);

    // Derivation: `press` is an operator worklist item and never asked at the
    // desk; the student check is a type check, the other two are event-wide.
    expect(OwedChecks::for($admission, null))->toBe([
        ['key' => 'student', 'label' => 'Student ticket', 'documentHint' => 'Bring a valid student ID', 'source' => 'type'],
        ['key' => OWED_EVENT_WRISTBAND, 'label' => 'Wristband handed out', 'documentHint' => null, 'source' => 'event'],
        ['key' => OWED_EVENT_BAG, 'label' => 'Bag check', 'documentHint' => null, 'source' => 'event'],
    ]);
});

it('lists the crew of the event: live crew admissions only, one row per person, by name', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $issue = app(IssueCrewAdmission::class);

    $zoe = ticketPerson(['display_name' => 'Zoe Zander']);
    $adam = ticketPerson(['display_name' => 'Adam Aal']);
    $kim = ticketPerson(['display_name' => 'Kim Kraft']);
    $lee = ticketPerson(['display_name' => 'Lee Left']);
    $mo = ticketPerson(['display_name' => 'Mo Elsewhere']);
    $ann = ticketPerson(['display_name' => 'Ann Attendee']);

    $issue->handle('asg-zoe', $eventId, $brand->getKey(), $zoe->id, 'crew');
    $issue->handle('asg-adam', $eventId, $brand->getKey(), $adam->id, 'crew');
    $issue->handle('asg-kim-1', $eventId, $brand->getKey(), $kim->id, 'crew');
    $issue->handle('asg-kim-2', $eventId, $brand->getKey(), $kim->id, 'crew');
    $issue->handle('asg-lee', $eventId, $brand->getKey(), $lee->id, 'crew')
        ->forceFill(['state' => AdmissionState::Revoked])->save();
    $issue->handle('asg-mo', (string) Str::ulid(), $brand->getKey(), $mo->id, 'crew');
    Admission::factory()->assigned($ann->id)->create(['event_id' => $eventId]);

    $otherBrand = Brand::factory()->create();
    $issue->handle('asg-other-brand', $eventId, $otherBrand->getKey(), ticketPerson(['display_name' => 'Ola Otherbrand'])->id, 'crew');

    // Derivation: Lee's badge is revoked, Mo crews another event, Ann holds a
    // registration ticket (no assignment), Ola belongs to another brand, and
    // Kim's two assignments are one person. Three remain, sorted by name.
    expect(EventCrew::for($brand->getKey(), $eventId))->toBe([
        ['user_id' => $adam->id, 'display_name' => 'Adam Aal'],
        ['user_id' => $kim->id, 'display_name' => 'Kim Kraft'],
        ['user_id' => $zoe->id, 'display_name' => 'Zoe Zander'],
    ]);
});

it('ignores another brand\'s profile and check-ins for the same event and admission id', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    $otherBrand = Brand::factory()->create();

    // The other brand's profile and entry are created first, then moved over.
    $foreignProfile = EntranceEventProfile::factory()->withDoorChecks([
        ['key' => '01j000000000000000000other1', 'label' => 'Other brand check', 'scope' => 'every_entry'],
    ])->create(['event_id' => $eventId]);
    DB::table('entrance_event_profiles')->where('id', $foreignProfile->id)->update(['brand_id' => $otherBrand->getKey()]);

    EntranceEventProfile::factory()->withDoorChecks(owedEventList())->create(['event_id' => $eventId]);
    $admission = Admission::factory()->create(['event_id' => $eventId]);

    $foreignEntry = CheckIn::factory()->create(['admission_id' => $admission->id, 'direction' => 'in']);
    DB::table('check_ins')->where('id', $foreignEntry->id)->update(['brand_id' => $otherBrand->getKey()]);

    // Derivation: only this brand's profile counts and the other brand's
    // accepted `in` is no entry here, so both checks are still owed.
    expect(owedEventKeys($admission))->toBe([OWED_EVENT_WRISTBAND, OWED_EVENT_BAG]);
});

it('leaves out crew whose holder has no person row or a blank name', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $issue = app(IssueCrewAdmission::class);

    $ada = ticketPerson(['display_name' => 'Ada Alive']);
    $blank = ticketPerson(['display_name' => '   ']);

    $issue->handle('asg-ada', $eventId, $brand->getKey(), $ada->id, 'crew');
    $issue->handle('asg-blank', $eventId, $brand->getKey(), $blank->id, 'crew');
    $issue->handle('asg-ghost', $eventId, $brand->getKey(), (string) Str::ulid(), 'crew');

    // Derivation: the ghost has no admission_people row (inner join drops
    // it) and the blank name is filtered, leaving Ada.
    expect(EventCrew::for($brand->getKey(), $eventId))->toBe([
        ['user_id' => $ada->id, 'display_name' => 'Ada Alive'],
    ]);
});
