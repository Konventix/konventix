<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\CheckInFromConsole;
use Konventix\Admission\Actions\CollapseCrewAdmissions;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Actions\RecordCheckIn;
use Konventix\Admission\Actions\RevokeCrewAdmission;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\CheckInRejectionReason;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Enums\ReentryPolicy;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Admission\Models\BadgeSetting;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\LabelJob;
use Konventix\Staffing\Events\CrewMemberAdded;
use Konventix\Staffing\Events\CrewMemberRemoved;

/**
 * The crew ticket of #661 (D-CRW-01): one per person and event, valid for the
 * whole event, issued when Staffing says the person is crew and revoked when it
 * says they are not. Replaces the shift-window tests of #134.
 *
 * Helpers prefixed `crewTicket*`, process-global (.ai/rules/tests.md).
 */
/**
 * Staffing's answer to "is this person crew?" is its `crew_members` row; the
 * listeners follow it, not the event (#661 review), so the helpers keep both.
 */
function crewTicketRow(string $brandId, string $eventId, string $userId): void
{
    DB::table('crew_members')->insertOrIgnore([
        'id' => (string) Str::ulid(), 'brand_id' => $brandId, 'event_id' => $eventId, 'user_id' => $userId,
        'added_manually' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function crewTicketAdded(string $brandId, string $eventId, string $userId): void
{
    crewTicketRow($brandId, $eventId, $userId);
    event(new CrewMemberAdded('crew-'.$userId, $eventId, $brandId, $userId, now()->toIso8601String()));
}

function crewTicketRemoved(string $brandId, string $eventId, string $userId): void
{
    DB::table('crew_members')->where('brand_id', $brandId)->where('event_id', $eventId)->where('user_id', $userId)->delete();
    event(new CrewMemberRemoved('crew-'.$userId, $eventId, $brandId, $userId, now()->toIso8601String()));
}

/**
 * An old-style crew ticket of before #661: tied to an assignment and a shift,
 * with a window around it.
 *
 * @param  array<string, mixed>  $attributes
 */
function crewTicketLegacy(string $eventId, string $userId, string $assignment, array $attributes = []): Admission
{
    return Admission::factory()->crew($userId)->create([
        'event_id' => $eventId,
        'assignment_id' => $assignment,
        'shift_id' => (string) Str::ulid(),
        'valid_from' => now()->subHours(2),
        'valid_until' => now()->addHours(6),
        'created_at' => now()->subDays(10),
        ...$attributes,
    ]);
}

it('issues one crew ticket for the whole event when Staffing announces a crew member', function (): void {
    Event::fake([AdmissionIssued::class]);
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    crewTicketAdded($brand->getKey(), $eventId, $userId);

    $ticket = Admission::query()->crew()->where('holder_user_id', $userId)->sole();

    expect($ticket->event_id)->toBe($eventId)
        ->and($ticket->registration_id)->toBeNull()
        ->and($ticket->role)->toBe('crew')
        ->and($ticket->state)->toBe(AdmissionState::Assigned)
        ->and($ticket->valid_from)->toBeNull()
        ->and($ticket->valid_until)->toBeNull()
        ->and($ticket->assignment_id)->toBeNull()
        ->and($ticket->shift_id)->toBeNull();
    Event::assertDispatched(AdmissionIssued::class, fn (AdmissionIssued $e): bool => $e->registrationId === null && $e->holderUserId === $userId);
});

it('gives a person who is crew through several routes one ticket, however often it is announced', function (): void {
    Event::fake([AdmissionIssued::class]);
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    crewTicketAdded($brand->getKey(), $eventId, $userId);
    crewTicketAdded($brand->getKey(), $eventId, $userId);
    app(IssueCrewAdmission::class)->handle($eventId, $brand->getKey(), $userId);

    expect(Admission::query()->crew()->where('holder_user_id', $userId)->count())->toBe(1);
    Event::assertDispatchedTimes(AdmissionIssued::class, 1);
});

it('keeps crew tickets apart by person, by event and by brand', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    [$a, $b] = [(string) Str::ulid(), (string) Str::ulid()];

    crewTicketAdded($brand->getKey(), $eventId, $a);
    crewTicketAdded($brand->getKey(), $eventId, $b);
    crewTicketAdded($brand->getKey(), (string) Str::ulid(), $a);

    expect(Admission::query()->crew()->count())->toBe(3);
});

it('clears a validity window an old crew ticket still carries, so the person is not held to a shift', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $old = crewTicketLegacy($eventId, $userId, 'asg-old');

    crewTicketAdded($brand->getKey(), $eventId, $userId);

    $old->refresh();
    expect(Admission::query()->crew()->count())->toBe(1)
        ->and($old->state)->toBe(AdmissionState::Assigned)
        ->and($old->valid_from)->toBeNull()
        ->and($old->valid_until)->toBeNull();
});

it('issues a new ticket to a person who is added again after being removed', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    crewTicketAdded($brand->getKey(), $eventId, $userId);
    $first = Admission::query()->crew()->sole();
    crewTicketRemoved($brand->getKey(), $eventId, $userId);
    crewTicketAdded($brand->getKey(), $eventId, $userId);

    expect($first->refresh()->state)->toBe(AdmissionState::Revoked)
        ->and(Admission::query()->crew()->where('state', '<>', 'revoked')->sole()->id)->not->toBe($first->id);
});

it('revokes the crew ticket of a person who is no longer crew, once, with a delta entry for the doors', function (): void {
    Event::fake([AdmissionRevoked::class]);
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $other = (string) Str::ulid();
    crewTicketAdded($brand->getKey(), $eventId, $userId);
    crewTicketAdded($brand->getKey(), $eventId, $other);

    crewTicketRemoved($brand->getKey(), $eventId, $userId);
    crewTicketRemoved($brand->getKey(), $eventId, $userId);

    $revoked = Admission::query()->crew()->where('holder_user_id', $userId)->sole();
    expect($revoked->state)->toBe(AdmissionState::Revoked)
        ->and(Admission::query()->crew()->where('holder_user_id', $other)->sole()->state)->toBe(AdmissionState::Assigned)
        ->and(EntranceDeltaEntry::withoutBrandScope()->where('admission_id', $revoked->id)->where('kind', EntranceDeltaEntry::KIND_REVOKED)->count())->toBe(1);
    Event::assertDispatchedTimes(AdmissionRevoked::class, 1);
    Event::assertDispatched(AdmissionRevoked::class, fn (AdmissionRevoked $e): bool => $e->reasonCode === 'crew_removed' && $e->registrationId === null);
});

it('revokes a crew ticket that was already checked in, and every old per-shift ticket of the person', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $a = crewTicketLegacy($eventId, $userId, 'asg-a');
    $b = crewTicketLegacy($eventId, $userId, 'asg-b');
    CheckIn::factory()->create(['admission_id' => $a->id]);

    crewTicketRemoved($brand->getKey(), $eventId, $userId);

    expect($a->refresh()->state)->toBe(AdmissionState::Revoked)
        ->and($b->refresh()->state)->toBe(AdmissionState::Revoked);
});

it('does nothing for a person who never had a crew ticket, and never touches a guest ticket', function (): void {
    Event::fake([AdmissionRevoked::class]);
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $guest = Admission::factory()->assigned($userId)->create(['event_id' => $eventId]);

    $revoked = app(RevokeCrewAdmission::class)->handle($eventId, $brand->getKey(), $userId);

    expect($revoked)->toBe([])
        ->and($guest->refresh()->state)->toBe(AdmissionState::Assigned);
    Event::assertNotDispatched(AdmissionRevoked::class);
});

describe('collapsing the old per-shift tickets of one person', function (): void {
    it('keeps the ticket that holds a tournament lock before anything else, so nobody leaves a tournament', function (): void {
        $brand = $this->withBrand();
        $eventId = (string) Str::ulid();
        $userId = (string) Str::ulid();
        $checkedIn = crewTicketLegacy($eventId, $userId, 'asg-1');
        $locked = crewTicketLegacy($eventId, $userId, 'asg-2', ['created_at' => now()->subDay()]);
        CheckIn::factory()->create(['admission_id' => $checkedIn->id]);
        AdmissionLock::factory()->create(['admission_id' => $locked->id]);

        $result = app(CollapseCrewAdmissions::class)->handle($brand->getKey(), $eventId, $userId);

        expect($result->survivor->id)->toBe($locked->id)
            ->and($result->revokedIds)->toBe([$checkedIn->id])
            ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $locked->id)->exists())->toBeTrue();
    });

    it('prefers the ticket with a check-in, then the one whose QR code was minted, then the oldest', function (): void {
        $brand = $this->withBrand();
        $eventId = (string) Str::ulid();

        // Check-in beats a minted code.
        $u1 = (string) Str::ulid();
        $minted = crewTicketLegacy($eventId, $u1, 'a1', ['token_issued_at' => now()->subDays(5), 'token_nonce_hash' => 'h']);
        $in = crewTicketLegacy($eventId, $u1, 'a2', ['created_at' => now()->subDay()]);
        CheckIn::factory()->create(['admission_id' => $in->id]);
        expect(app(CollapseCrewAdmissions::class)->handle($brand->getKey(), $eventId, $u1)->survivor->id)->toBe($in->id);

        // Among minted codes the earliest minted stays.
        $u2 = (string) Str::ulid();
        $late = crewTicketLegacy($eventId, $u2, 'b1', ['token_issued_at' => now()->subDay(), 'token_nonce_hash' => 'h', 'created_at' => now()->subDays(9)]);
        $early = crewTicketLegacy($eventId, $u2, 'b2', ['token_issued_at' => now()->subDays(4), 'token_nonce_hash' => 'h', 'created_at' => now()->subDays(2)]);
        expect(app(CollapseCrewAdmissions::class)->handle($brand->getKey(), $eventId, $u2)->survivor->id)->toBe($early->id)
            ->and($late->refresh()->state)->toBe(AdmissionState::Revoked);

        // A minted code beats an unseen one, whatever their age.
        $u3 = (string) Str::ulid();
        $unseen = crewTicketLegacy($eventId, $u3, 'c1', ['created_at' => now()->subDays(9)]);
        $seen = crewTicketLegacy($eventId, $u3, 'c2', ['token_issued_at' => now()->subDay(), 'token_nonce_hash' => 'h']);
        expect(app(CollapseCrewAdmissions::class)->handle($brand->getKey(), $eventId, $u3)->survivor->id)->toBe($seen->id)
            ->and($unseen->refresh()->state)->toBe(AdmissionState::Revoked)
            ->and($minted->refresh()->state)->toBe(AdmissionState::Revoked);

        // Nothing to tell them apart: the oldest, then the lowest id.
        $u4 = (string) Str::ulid();
        $newer = crewTicketLegacy($eventId, $u4, 'd1', ['created_at' => now()->subDay()]);
        $older = crewTicketLegacy($eventId, $u4, 'd2', ['created_at' => now()->subDays(3)]);
        expect(app(CollapseCrewAdmissions::class)->handle($brand->getKey(), $eventId, $u4)->survivor->id)->toBe($older->id)
            ->and($newer->refresh()->state)->toBe(AdmissionState::Revoked);
    });

    it('revokes duplicates like any ticket, leaves the survivor untouched at the door and clears its window', function (): void {
        Event::fake([AdmissionRevoked::class]);
        $brand = $this->withBrand();
        $eventId = (string) Str::ulid();
        $userId = (string) Str::ulid();
        $keep = crewTicketLegacy($eventId, $userId, 'asg-1', ['token_issued_at' => now()->subDay(), 'token_nonce_hash' => 'h']);
        $drop = crewTicketLegacy($eventId, $userId, 'asg-2');

        $result = app(CollapseCrewAdmissions::class)->handle($brand->getKey(), $eventId, $userId);

        expect($result->survivor->id)->toBe($keep->id)
            ->and($result->windowCleared)->toBeTrue()
            ->and($keep->refresh()->valid_until)->toBeNull()
            ->and($keep->state)->toBe(AdmissionState::Assigned)
            ->and($drop->refresh()->state)->toBe(AdmissionState::Revoked)
            ->and(EntranceDeltaEntry::withoutBrandScope()->where('admission_id', $keep->id)->count())->toBe(0)
            ->and(EntranceDeltaEntry::withoutBrandScope()->where('admission_id', $drop->id)->where('kind', EntranceDeltaEntry::KIND_REVOKED)->count())->toBe(1);
        Event::assertDispatchedTimes(AdmissionRevoked::class, 1);
        Event::assertDispatched(AdmissionRevoked::class, fn (AdmissionRevoked $e): bool => $e->admissionId === $drop->id && $e->reasonCode === 'crew_duplicate');

        // Idempotent: a second pass finds one ticket and changes nothing.
        $again = app(CollapseCrewAdmissions::class)->handle($brand->getKey(), $eventId, $userId);
        expect($again->changed())->toBeFalse();
        Event::assertDispatchedTimes(AdmissionRevoked::class, 1);
    });

    it('carries a printed first label over, so the survivor\'s first check-in prints no second badge', function (): void {
        $brand = $this->withBrand();
        $eventId = (string) Str::ulid();
        $userId = (string) Str::ulid();
        $keep = crewTicketLegacy($eventId, $userId, 'asg-1', ['token_issued_at' => now()->subDay(), 'token_nonce_hash' => 'h']);
        $drop = crewTicketLegacy($eventId, $userId, 'asg-2');
        $label = LabelJob::factory()->create(['event_id' => $eventId, 'admission_id' => $drop->id, 'kind' => LabelJobKind::First, 'status' => LabelJobStatus::Printed]);
        $setting = BadgeSetting::query()->create([
            'admission_id' => $drop->id, 'holder_user_id' => $userId,
            'fields' => ['username' => true, 'name' => false, 'seat' => true, 'ticket_type' => true, 'social_handles' => false],
        ]);

        $result = app(CollapseCrewAdmissions::class)->handle($brand->getKey(), $eventId, $userId);

        expect($result->labelsCarriedOver)->toBe(1)
            ->and($label->refresh()->admission_id)->toBe($keep->id)
            ->and($setting->refresh()->admission_id)->toBe($keep->id);
    });

    it('does not move a printed label onto a survivor that has its own', function (): void {
        $brand = $this->withBrand();
        $eventId = (string) Str::ulid();
        $userId = (string) Str::ulid();
        $keep = crewTicketLegacy($eventId, $userId, 'asg-1', ['token_issued_at' => now()->subDay(), 'token_nonce_hash' => 'h']);
        $drop = crewTicketLegacy($eventId, $userId, 'asg-2');
        LabelJob::factory()->create(['event_id' => $eventId, 'admission_id' => $keep->id, 'kind' => LabelJobKind::First, 'status' => LabelJobStatus::Printed]);
        $other = LabelJob::factory()->create(['event_id' => $eventId, 'admission_id' => $drop->id, 'kind' => LabelJobKind::First, 'status' => LabelJobStatus::Printed]);

        $result = app(CollapseCrewAdmissions::class)->handle($brand->getKey(), $eventId, $userId);

        expect($result->labelsCarriedOver)->toBe(0)
            ->and($other->refresh()->admission_id)->toBe($drop->id);
    });
});

describe('the door', function (): void {
    function crewTicketCalendar(string $eventId): void
    {
        EntranceEventProfile::factory()
            ->withDays([['day_id' => (string) Str::ulid(), 'date' => now()->addDays(3)->format('Y-m-d'), 'sequence' => 1, 'label' => 'Day 1']])
            ->create(['event_id' => $eventId]);
    }

    it('lets crew in before the first event day, at any hour, while a guest is refused', function (): void {
        $this->withBrand();
        $eventId = (string) Str::ulid();
        crewTicketCalendar($eventId);
        $crew = Admission::factory()->crew()->create(['event_id' => $eventId]);
        $guest = Admission::factory()->assigned()->create(['event_id' => $eventId]);

        $buildUp = app(RecordCheckIn::class)->handle($crew, $eventId, 'crew-buildup', now()->setTime(3, 0));
        $refused = app(RecordCheckIn::class)->handle($guest, $eventId, 'guest-buildup', now()->setTime(3, 0));

        expect($buildUp->result)->toBe(CheckInResult::Accepted)
            ->and($buildUp->event_day_id)->toBeNull()
            ->and($refused->reason_code)->toBe(CheckInRejectionReason::OutsideEventDay->value);
    });

    it('still refuses a revoked crew ticket outside the event days, and a crew ticket of another event', function (): void {
        $this->withBrand();
        $eventId = (string) Str::ulid();
        crewTicketCalendar($eventId);
        $revoked = Admission::factory()->crew()->revoked()->create(['event_id' => $eventId]);

        $checkIn = app(RecordCheckIn::class)->handle($revoked, $eventId, 'crew-revoked', now());

        expect($checkIn->reason_code)->toBe(CheckInRejectionReason::AdmissionNotValid->value);
    });
});

it('follows the crew list and not the order its events arrive in', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    // Added, then removed, then added again; the handlers meet them out of order.
    // The list says they are crew, so the stale removal does nothing.
    crewTicketRow($brand->getKey(), $eventId, $userId);
    event(new CrewMemberAdded('c1', $eventId, $brand->getKey(), $userId, now()->toIso8601String()));
    event(new CrewMemberRemoved('c1', $eventId, $brand->getKey(), $userId, now()->toIso8601String()));

    expect(Admission::query()->crew()->where('holder_user_id', $userId)->sole()->state)->toBe(AdmissionState::Assigned);

    // The other way round: the person is gone, the stale "added" must not mint a ticket.
    $gone = (string) Str::ulid();
    event(new CrewMemberAdded('c2', $eventId, $brand->getKey(), $gone, now()->toIso8601String()));

    expect(Admission::query()->crew()->where('holder_user_id', $gone)->count())->toBe(0);
});

it('names the duplicate that held a ticket lock and releases locks a failed run left behind', function (): void {
    // The revocation's listeners do not run, as if the release threw after the commit.
    Event::fake([AdmissionRevoked::class]);
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $keep = crewTicketLegacy($eventId, $userId, 'asg-1', ['token_issued_at' => now()->subDay(), 'token_nonce_hash' => 'h']);
    $drop = crewTicketLegacy($eventId, $userId, 'asg-2');
    AdmissionLock::factory()->create(['admission_id' => $keep->id]);
    AdmissionLock::factory()->create(['admission_id' => $drop->id]);

    $result = app(CollapseCrewAdmissions::class)->handle($brand->getKey(), $eventId, $userId);

    expect($result->lockedRevokedIds)->toBe([$drop->id]);

    // The release of the revoked duplicate's lock never ran (its listener threw
    // after the commit): the next run finds the lock and releases it.
    expect(AdmissionLock::withoutBrandScope()->where('admission_id', $drop->id)->count())->toBe(1);

    $this->artisan('admission:normalize-crew-tickets')->expectsOutputToContain('1 lock(s) of tickets revoked earlier')->assertSuccessful();

    expect(AdmissionLock::withoutBrandScope()->where('admission_id', $drop->id)->count())->toBe(0)
        ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $keep->id)->count())->toBe(1);
});

it('says in its output which duplicate held a ticket lock, also on a dry run', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $keep = crewTicketLegacy($eventId, $userId, 'asg-1', ['token_issued_at' => now()->subDay(), 'token_nonce_hash' => 'h']);
    $drop = crewTicketLegacy($eventId, $userId, 'asg-2');
    AdmissionLock::factory()->create(['admission_id' => $keep->id]);
    AdmissionLock::factory()->create(['admission_id' => $drop->id]);

    $this->artisan('admission:normalize-crew-tickets', ['--dry-run' => true])
        ->expectsOutputToContain('held a ticket lock')
        ->assertSuccessful();

    expect($drop->refresh()->state)->toBe(AdmissionState::Assigned);
});

describe('re-entry', function (): void {
    function crewTicketPolicy(ReentryPolicy $policy, bool $inDays = true): string
    {
        $eventId = (string) Str::ulid();
        EntranceEventProfile::factory()->policy($policy)
            ->withDays([['day_id' => (string) Str::ulid(), 'date' => ($inDays ? now() : now()->addDays(3))->format('Y-m-d'), 'sequence' => 1, 'label' => 'Day 1']])
            ->create(['event_id' => $eventId]);

        return $eventId;
    }

    it('lets crew step out and come back under once_only and once_per_day, while a guest is refused', function (string $policy): void {
        $this->withBrand();
        $eventId = crewTicketPolicy(ReentryPolicy::from($policy));
        $crew = Admission::factory()->crew()->create(['event_id' => $eventId]);
        $guest = Admission::factory()->assigned()->create(['event_id' => $eventId]);
        $core = app(RecordCheckIn::class);

        $results = [
            $core->handle($crew, $eventId, 'c-in-1', now(), direction: 'in')->result,
            $core->handle($crew, $eventId, 'c-out', now(), direction: 'out')->result,
            $core->handle($crew, $eventId, 'c-in-2', now(), direction: 'in')->result,
        ];
        $core->handle($guest, $eventId, 'g-in-1', now(), direction: 'in');
        $core->handle($guest, $eventId, 'g-out', now(), direction: 'out');
        $guestAgain = $core->handle($guest, $eventId, 'g-in-2', now(), direction: 'in');

        expect($results)->each->toBe(CheckInResult::Accepted)
            ->and(CheckIn::withoutBrandScope()->where('admission_id', $crew->id)->count())->toBe(3)
            ->and($guestAgain->reason_code)->toBe(CheckInRejectionReason::ReentryNotPermitted->value);
    })->with(['once_only', 'once_per_day']);

    it('still refuses a revoked crew ticket on the way back in', function (): void {
        $this->withBrand();
        $eventId = crewTicketPolicy(ReentryPolicy::OnceOnly);
        $crew = Admission::factory()->crew()->create(['event_id' => $eventId]);
        app(RecordCheckIn::class)->handle($crew, $eventId, 'r-in-1', now());
        $crew->forceFill(['state' => AdmissionState::Revoked])->save();

        $again = app(RecordCheckIn::class)->handle($crew->refresh(), $eventId, 'r-in-2', now());

        expect($again->reason_code)->toBe(CheckInRejectionReason::AdmissionNotValid->value);
    });

    it('lets crew arrive a second time outside the event days', function (string $policy): void {
        $this->withBrand();
        $eventId = crewTicketPolicy(ReentryPolicy::from($policy), inDays: false);
        $crew = Admission::factory()->crew()->create(['event_id' => $eventId]);
        $core = app(RecordCheckIn::class);

        $first = $core->handle($crew, $eventId, 'o-in-1', now()->setTime(3, 0));
        $core->handle($crew, $eventId, 'o-out', now()->setTime(4, 0), direction: 'out');
        $second = $core->handle($crew, $eventId, 'o-in-2', now()->setTime(5, 0));

        expect($first->result)->toBe(CheckInResult::Accepted)
            ->and($second->result)->toBe(CheckInResult::Accepted)
            ->and($second->event_day_id)->toBeNull();
    })->with(['once_only', 'once_per_day']);

    it('lets crew back in from the console too, where the guard reads the last direction', function (): void {
        $brand = $this->withBrand();
        $eventId = crewTicketPolicy(ReentryPolicy::OnceOnly);
        $crew = Admission::factory()->crew()->create(['event_id' => $eventId]);
        $console = app(CheckInFromConsole::class);
        $actor = (string) Str::ulid();

        $console->handle($crew, $eventId, $actor, 'in');
        $console->handle($crew, $eventId, $actor, 'out');
        $back = $console->handle($crew, $eventId, $actor, 'in');

        expect($back->result)->toBe(CheckInResult::Accepted);
    });
});
