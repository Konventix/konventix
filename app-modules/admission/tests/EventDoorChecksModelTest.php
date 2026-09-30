<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceEventProfile;

/**
 * The storage half of the entrance PWA's slice 3 (#328): who operated the
 * device on a check-in, the event-wide check list on the event profile, and
 * the one definition of a check-in that "counts".
 */
it('adds the operator columns to check_ins and door_checks to the event profile', function (): void {
    expect(Schema::hasColumns('check_ins', ['operator_user_id', 'operator_label']))->toBeTrue()
        ->and(Schema::hasColumn('entrance_event_profiles', 'door_checks'))->toBeTrue();
});

it('keeps the operator of a check-in either as a user or as free text', function (): void {
    $this->withBrand();
    $userId = (string) Str::ulid();

    $named = CheckIn::factory()->create(['operator_user_id' => $userId]);
    $typed = CheckIn::factory()->create(['operator_label' => 'Kim from the bar']);

    expect($named->fresh()->operator_user_id)->toBe($userId)
        ->and($named->fresh()->operator_label)->toBeNull()
        ->and($typed->fresh()->operator_label)->toBe('Kim from the bar')
        ->and($typed->fresh()->operator_user_id)->toBeNull();
});

it('scopes standing to accepted check-ins', function (): void {
    $this->withBrand();
    $admission = Admission::factory()->create();

    $accepted = CheckIn::factory()->create(['admission_id' => $admission->id]);
    CheckIn::factory()->rejected('outside_event_day')->create(['admission_id' => $admission->id]);

    // Derivation: two rows, one accepted and one rejected. Only the accepted
    // one stands; Slice 5 adds "and not cancelled" to the same scope.
    expect(CheckIn::query()->standing()->pluck('id')->all())->toBe([$accepted->id]);
});

it('reads the event checks off the profile, skipping malformed entries and defaulting an unknown scope', function (): void {
    $this->withBrand();
    $profile = EntranceEventProfile::factory()->withDoorChecks([
        ['key' => '01j0000000000000000000abcd', 'label' => 'Wristband handed out', 'scope' => 'first_entry'],
        ['key' => '01j0000000000000000000efgh', 'label' => 'Bag check', 'scope' => 'every_entry'],
        ['label' => 'No key at all'],
        'not even an array',
        ['key' => '01j0000000000000000000jklm', 'label' => 'Odd scope', 'scope' => 'weekly'],
    ])->create();

    // Derivation: entries 3 and 4 have no key / are no array and are skipped;
    // entry 5's unknown scope reads as the stricter every_entry.
    expect($profile->fresh()->eventDoorChecks())->toBe([
        ['key' => '01j0000000000000000000abcd', 'label' => 'Wristband handed out', 'scope' => 'first_entry'],
        ['key' => '01j0000000000000000000efgh', 'label' => 'Bag check', 'scope' => 'every_entry'],
        ['key' => '01j0000000000000000000jklm', 'label' => 'Odd scope', 'scope' => 'every_entry'],
    ]);
});

it('has no event checks on a profile without any, or without a profile', function (): void {
    $this->withBrand();
    $bare = EntranceEventProfile::factory()->create();

    expect($bare->eventDoorChecks())->toBe([])
        ->and(EventDoorCheckData::ofProfile($bare))->toBe([])
        ->and(EventDoorCheckData::ofProfile(null))->toBe([]);
});

it('turns profile checks into data objects in list order', function (): void {
    $this->withBrand();
    $profile = EntranceEventProfile::factory()->withDoorChecks([
        ['key' => '01j0000000000000000000abcd', 'label' => 'Wristband handed out', 'scope' => 'first_entry'],
    ])->create();

    $data = EventDoorCheckData::ofProfile($profile);

    expect($data)->toHaveCount(1)
        ->and($data[0]->toArray())->toBe(['key' => '01j0000000000000000000abcd', 'label' => 'Wristband handed out', 'scope' => 'first_entry']);
});

it('reads a stored scalar as no checks instead of throwing', function (): void {
    $this->withBrand();
    $profile = EntranceEventProfile::factory()->create();

    foreach (['abc', 5, true] as $scalar) {
        DB::table('entrance_event_profiles')->where('id', $profile->id)->update(['door_checks' => json_encode($scalar)]);

        expect($profile->fresh()->eventDoorChecks())->toBe([]);
    }
});

it('skips checks whose key or label is empty', function (): void {
    $this->withBrand();
    $profile = EntranceEventProfile::factory()->withDoorChecks([
        ['key' => '', 'label' => 'No key', 'scope' => 'first_entry'],
        ['key' => '01j0000000000000000000abcd', 'label' => '', 'scope' => 'first_entry'],
        ['key' => '01j0000000000000000000efgh', 'label' => 'Kept', 'scope' => 'first_entry'],
    ])->create();

    // Derivation: entries 1 and 2 have an empty key / label; only entry 3 stays.
    expect($profile->fresh()->eventDoorChecks())->toBe([
        ['key' => '01j0000000000000000000efgh', 'label' => 'Kept', 'scope' => 'first_entry'],
    ]);
});
