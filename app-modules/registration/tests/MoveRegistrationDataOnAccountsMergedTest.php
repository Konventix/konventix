<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Models\EntryConditionAssertion;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;

/**
 * #285 (spec B8): a merge moves the closed account's registrations,
 * waitlist entries and entry-condition declarations. Two live
 * registrations for the same event are both kept and flagged — never
 * deleted (ruling); actor columns stay.
 */
it('moves registrations, waitlist entries and declarations to the survivor', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $approver = (string) Str::ulid();
    $type = RegistrationType::factory()->create();

    $registration = Registration::factory()->forType($type)->forRegistrant($closed)->confirmed()->create(['approved_by_user_id' => $approver]);
    $waiting = WaitlistEntry::factory()->forType($type)->create(['registrant_user_id' => $closed]);
    $declaration = EntryConditionAssertion::factory()->create(['subject_user_id' => $closed]);
    $someoneElse = Registration::factory()->forType($type)->forRegistrant((string) Str::ulid())->create();

    // A second brand's rows: the merge runs where BrandScope reads nothing,
    // so only `withoutBrandScope()` finds them.
    $this->withBrand(Brand::factory()->create());
    $otherType = RegistrationType::factory()->create();
    $otherRegistration = Registration::factory()->forType($otherType)->forRegistrant($closed)->confirmed()->create();
    $otherWaiting = WaitlistEntry::factory()->forType($otherType)->create(['registrant_user_id' => $closed]);
    $otherDeclaration = EntryConditionAssertion::factory()->create(['subject_user_id' => $closed]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($registration->refresh()->registrant_user_id)->toBe($survivor)
        ->and($registration->approved_by_user_id)->toBe($approver)
        ->and($waiting->refresh()->registrant_user_id)->toBe($survivor)
        ->and($declaration->refresh()->subject_user_id)->toBe($survivor)
        ->and($someoneElse->refresh()->registrant_user_id)->not->toBe($survivor)
        ->and(Registration::withoutBrandScope()->whereKey($otherRegistration->getKey())->value('registrant_user_id'))->toBe($survivor)
        ->and(WaitlistEntry::withoutBrandScope()->whereKey($otherWaiting->getKey())->value('registrant_user_id'))->toBe($survivor)
        ->and(EntryConditionAssertion::withoutBrandScope()->whereKey($otherDeclaration->getKey())->value('subject_user_id'))->toBe($survivor)
        ->and(identityMergeLines($report, 'registration'))->toBe([
            ['module' => 'registration', 'what' => 'Registrations', 'count' => 2],
            ['module' => 'registration', 'what' => 'Waitlist entries', 'count' => 2],
            ['module' => 'registration', 'what' => 'Entry condition declarations', 'count' => 2],
        ]);
});

it('keeps both live registrations for the same event and flags them', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $type = RegistrationType::factory()->create();

    $kept = Registration::factory()->forType($type)->forRegistrant($survivor)->confirmed()->create();
    $double = Registration::factory()->forType($type)->forRegistrant($closed)->confirmed()->create(['event_id' => $kept->event_id]);

    $report = identityMergeDispatch($survivor, $closed);

    expect(Registration::withoutBrandScope()->whereKey([$kept->getKey(), $double->getKey()])->pluck('registrant_user_id')->unique()->all())->toBe([$survivor])
        ->and(identityMergeLines($report, 'registration', 'conflicts'))->toBe([[
            'module' => 'registration',
            'what' => 'Registration for an event both accounts registered for',
            'resolution' => 'Both registrations are kept; review them with the person.',
        ]]);
});

it('flags two live waitlist entries for the same ticket type', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $type = RegistrationType::factory()->create();
    WaitlistEntry::factory()->forType($type)->create(['registrant_user_id' => $survivor]);
    WaitlistEntry::factory()->forType($type)->create(['registrant_user_id' => $closed]);

    $report = identityMergeDispatch($survivor, $closed);

    expect(WaitlistEntry::withoutBrandScope()->where('registrant_user_id', $survivor)->count())->toBe(2)
        ->and(array_column(identityMergeLines($report, 'registration', 'conflicts'), 'what'))->toBe(['Waitlist entry for a ticket type both accounts queued for']);
});

it('changes nothing when the merge is delivered again', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $registration = Registration::factory()->forRegistrant($closed)->create();

    identityMergeDispatch($survivor, $closed);
    $before = $registration->refresh()->updated_at;
    $again = identityMergeDispatch($survivor, $closed);

    expect($again->toArray())->toBe(['moved' => [], 'conflicts' => []])
        ->and($registration->refresh()->updated_at->equalTo($before))->toBeTrue();
});
