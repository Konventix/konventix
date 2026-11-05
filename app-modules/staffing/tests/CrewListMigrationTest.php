<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Models\LabelJob;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\Team;

/*
 * The data migration behind the crew list (#661): two commands, run by the
 * operator after the deploy, each with a dry run, each idempotent, sending
 * nothing. The before-states below are what production can hold: a person with
 * one ticket per shift (windows and all), with and without check-ins, a person
 * whose shifts were released, people with only an offer, and an event that is
 * over.
 *
 * Helpers prefixed `crewMigration*` (process-global, .ai/rules/tests.md).
 */

/**
 * One shift of a team of the event with a role; the person holds it in the
 * given state. Mirrors the data D-STF-01 produced before #661: an assignment
 * and, for an accepted one, a crew ticket with a window and an `assignment_id`.
 *
 * @return array{assignment: Assignment, ticket: Admission|null, team: Team}
 */
function crewMigrationShift(string $brandId, string $eventId, string $userId, ?Team $team = null, AssignmentState $state = AssignmentState::Accepted, bool $ticket = true): array
{
    $team ??= Team::factory()->forEvent($eventId)->create();
    $shift = Shift::factory()->forTeam($team)->create(['event_id' => $eventId]);
    $role = ShiftRole::factory()->forShift($shift)->create();
    $assignment = Assignment::factory()->create(['shift_role_id' => $role->id, 'shift_id' => $shift->id, 'user_id' => $userId, 'state' => $state]);
    $legacy = $ticket ? Admission::factory()->crew($userId)->create([
        'event_id' => $eventId,
        'assignment_id' => $assignment->id,
        'shift_id' => $shift->id,
        'valid_from' => $shift->starts_at->subHours(2),
        'valid_until' => $shift->ends_at->addHours(2),
        'state' => $state === AssignmentState::Released ? AdmissionState::Revoked : AdmissionState::Assigned,
        'created_at' => now()->subDays(20 - Admission::withoutBrandScope()->count()),
    ]) : null;

    return ['assignment' => $assignment, 'ticket' => $legacy, 'team' => $team];
}

function crewMigrationRun(string $command, array $options = []): string
{
    Artisan::call($command, $options);

    return Artisan::output();
}

function crewMigrationWorld(): array
{
    $brand = test()->withBrand();
    $summary = EventSummary::factory()->create(['state' => 'published']);
    $over = EventSummary::factory()->create(['state' => 'concluded']);

    return [$brand, $summary->event_id, $over->event_id];
}

it('turns active assignments into crew list rows with a cell per team, and nothing for released or offered ones', function (): void {
    [$brand, $eventId] = crewMigrationWorld();
    [$active, $twoTeams, $released, $offered, $declined] = array_map(fn () => (string) Str::ulid(), range(1, 5));
    $door = Team::factory()->forEvent($eventId)->create();
    crewMigrationShift($brand->id, $eventId, $active, $door, ticket: false);
    crewMigrationShift($brand->id, $eventId, $twoTeams, $door, ticket: false);
    crewMigrationShift($brand->id, $eventId, $twoTeams, null, ticket: false);
    crewMigrationShift($brand->id, $eventId, $released, state: AssignmentState::Released, ticket: false);
    crewMigrationShift($brand->id, $eventId, $offered, state: AssignmentState::Offered, ticket: false);
    crewMigrationShift($brand->id, $eventId, $declined, state: AssignmentState::Declined, ticket: false);

    crewMigrationRun('staffing:backfill-crew-list');

    $rows = CrewMember::withoutBrandScope()->where('event_id', $eventId)->get()->keyBy('user_id');
    expect($rows->keys()->sort()->values()->all())->toBe(collect([$active, $twoTeams])->sort()->values()->all())
        ->and($rows[$active]->added_manually)->toBeFalse()
        ->and(CrewTeamMembership::withoutBrandScope()->where('crew_member_id', $rows[$active]->id)->pluck('team_id')->all())->toBe([$door->id])
        ->and(CrewTeamMembership::withoutBrandScope()->where('crew_member_id', $rows[$twoTeams]->id)->count())->toBe(2)
        ->and(CrewTeamMembership::withoutBrandScope()->where('from_shift', false)->count())->toBe(0);
});

it('does nothing in a dry run, and reports the real numbers', function (): void {
    [$brand, $eventId] = crewMigrationWorld();
    $user = (string) Str::ulid();
    crewMigrationShift($brand->id, $eventId, $user, ticket: false);

    $output = crewMigrationRun('staffing:backfill-crew-list', ['--dry-run' => true]);

    expect($output)->toContain('Would handle 1 person-event pair(s): 1 crew list row(s) and 1 team cell(s)')
        ->and(CrewMember::withoutBrandScope()->count())->toBe(0)
        ->and(CrewTeamMembership::withoutBrandScope()->count())->toBe(0);
});

it('is idempotent: a second run changes nothing and creates nothing', function (): void {
    [$brand, $eventId] = crewMigrationWorld();
    $user = (string) Str::ulid();
    crewMigrationShift($brand->id, $eventId, $user);
    crewMigrationRun('staffing:backfill-crew-list');
    $before = [CrewMember::withoutBrandScope()->pluck('id')->all(), CrewTeamMembership::withoutBrandScope()->pluck('id')->all(), Admission::withoutBrandScope()->count()];

    $output = crewMigrationRun('staffing:backfill-crew-list');

    expect($output)->toContain('0 crew list row(s) and 0 team cell(s) created')
        ->and([CrewMember::withoutBrandScope()->pluck('id')->all(), CrewTeamMembership::withoutBrandScope()->pluck('id')->all(), Admission::withoutBrandScope()->count()])->toBe($before);
});

it('pages through any number of assignments in small chunks', function (): void {
    [$brand, $eventId] = crewMigrationWorld();
    $users = array_map(fn () => (string) Str::ulid(), range(1, 7));
    $team = Team::factory()->forEvent($eventId)->create();

    foreach ($users as $user) {
        crewMigrationShift($brand->id, $eventId, $user, $team, ticket: false);
    }

    crewMigrationRun('staffing:backfill-crew-list', ['--chunk' => 2]);

    expect(CrewMember::withoutBrandScope()->count())->toBe(7);
});

it('announces crew of a live event for ticketing but writes the rows quietly for an event that is over', function (): void {
    [$brand, $eventId, $overId] = crewMigrationWorld();
    [$live, $past] = [(string) Str::ulid(), (string) Str::ulid()];
    crewMigrationShift($brand->id, $eventId, $live, ticket: false);
    crewMigrationShift($brand->id, $overId, $past, ticket: false);

    crewMigrationRun('staffing:backfill-crew-list');

    expect(Admission::withoutBrandScope()->crew()->pluck('holder_user_id')->all())->toBe([$live])
        ->and(CrewMember::withoutBrandScope()->count())->toBe(2);
});

it('sends nothing to anybody, in either command', function (): void {
    [$brand, $eventId] = crewMigrationWorld();
    Mail::fake();
    Notification::fake();
    $user = (string) Str::ulid();
    crewMigrationShift($brand->id, $eventId, $user);
    crewMigrationShift($brand->id, $eventId, $user);

    crewMigrationRun('staffing:backfill-crew-list');
    crewMigrationRun('admission:normalize-crew-tickets');

    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
});

describe('a person with old per-shift tickets', function (): void {
    it('keeps one ticket for a person with three and no check-in, preferring the one whose QR code was minted, and revokes the others for the door', function (): void {
        [$brand, $eventId] = crewMigrationWorld();
        $user = (string) Str::ulid();
        $tickets = array_map(fn () => crewMigrationShift($brand->id, $eventId, $user)['ticket'], range(1, 3));
        $tickets[1]->forceFill(['token_issued_at' => now()->subDays(3), 'token_nonce_hash' => 'h'])->save();

        crewMigrationRun('admission:normalize-crew-tickets');

        $states = collect($tickets)->map(fn (Admission $ticket) => $ticket->refresh()->state);
        expect($states[1])->toBe(AdmissionState::Assigned)
            ->and($states[0])->toBe(AdmissionState::Revoked)
            ->and($states[2])->toBe(AdmissionState::Revoked)
            ->and($tickets[1]->valid_from)->toBeNull()
            ->and($tickets[1]->valid_until)->toBeNull()
            // The survivor is untouched at the door; each duplicate is revoked.
            ->and(EntranceDeltaEntry::withoutBrandScope()->where('admission_id', $tickets[1]->id)->count())->toBe(0)
            ->and(EntranceDeltaEntry::withoutBrandScope()->whereIn('admission_id', [$tickets[0]->id, $tickets[2]->id])->where('kind', EntranceDeltaEntry::KIND_REVOKED)->count())->toBe(2);
    });

    it('keeps the ticket with the check-in, so the person who is inside stays inside', function (): void {
        [$brand, $eventId] = crewMigrationWorld();
        $user = (string) Str::ulid();
        $a = crewMigrationShift($brand->id, $eventId, $user)['ticket'];
        $b = crewMigrationShift($brand->id, $eventId, $user)['ticket'];
        $a->forceFill(['token_issued_at' => now()->subDays(3), 'token_nonce_hash' => 'h'])->save();
        CheckIn::factory()->create(['admission_id' => $b->id, 'holder_user_id' => $user]);

        crewMigrationRun('admission:normalize-crew-tickets');

        expect($b->refresh()->state)->toBe(AdmissionState::Assigned)
            ->and($a->refresh()->state)->toBe(AdmissionState::Revoked);
    });

    it('keeps the ticket that holds a tournament lock', function (): void {
        [$brand, $eventId] = crewMigrationWorld();
        $user = (string) Str::ulid();
        $a = crewMigrationShift($brand->id, $eventId, $user)['ticket'];
        $b = crewMigrationShift($brand->id, $eventId, $user)['ticket'];
        CheckIn::factory()->create(['admission_id' => $a->id, 'holder_user_id' => $user]);
        AdmissionLock::factory()->create(['admission_id' => $b->id]);

        crewMigrationRun('admission:normalize-crew-tickets');

        expect($b->refresh()->state)->toBe(AdmissionState::Assigned)
            ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $b->id)->exists())->toBeTrue();
    });

    it('carries a printed label of a revoked duplicate to the survivor', function (): void {
        [$brand, $eventId] = crewMigrationWorld();
        $user = (string) Str::ulid();
        $a = crewMigrationShift($brand->id, $eventId, $user)['ticket'];
        $b = crewMigrationShift($brand->id, $eventId, $user)['ticket'];
        $a->forceFill(['token_issued_at' => now()->subDays(3), 'token_nonce_hash' => 'h'])->save();
        $label = LabelJob::factory()->create(['event_id' => $eventId, 'admission_id' => $b->id, 'kind' => LabelJobKind::First, 'status' => LabelJobStatus::Printed]);

        crewMigrationRun('admission:normalize-crew-tickets');

        expect($label->refresh()->admission_id)->toBe($a->id);
    });

    it('clears the window of a person with a single ticket and leaves a released person revoked', function (): void {
        [$brand, $eventId] = crewMigrationWorld();
        [$one, $gone] = [(string) Str::ulid(), (string) Str::ulid()];
        $ticket = crewMigrationShift($brand->id, $eventId, $one)['ticket'];
        $released = crewMigrationShift($brand->id, $eventId, $gone, state: AssignmentState::Released)['ticket'];

        crewMigrationRun('admission:normalize-crew-tickets');

        expect($ticket->refresh()->valid_until)->toBeNull()
            ->and($ticket->state)->toBe(AdmissionState::Assigned)
            ->and($released->refresh()->state)->toBe(AdmissionState::Revoked);
    });

    it('does nothing in a dry run and nothing the second time', function (): void {
        [$brand, $eventId] = crewMigrationWorld();
        Event::fake([AdmissionRevoked::class, AdmissionIssued::class]);
        $user = (string) Str::ulid();
        $a = crewMigrationShift($brand->id, $eventId, $user)['ticket'];
        $b = crewMigrationShift($brand->id, $eventId, $user)['ticket'];

        $dry = crewMigrationRun('admission:normalize-crew-tickets', ['--dry-run' => true]);

        expect($dry)->toContain('Would handle 1 crew member(s): 1 window(s) cleared, 1 duplicate ticket(s) revoked')
            ->and($a->refresh()->state)->toBe(AdmissionState::Assigned)
            ->and($b->refresh()->state)->toBe(AdmissionState::Assigned)
            ->and($a->valid_until)->not->toBeNull();
        Event::assertNotDispatched(AdmissionRevoked::class);

        crewMigrationRun('admission:normalize-crew-tickets');
        $again = crewMigrationRun('admission:normalize-crew-tickets');

        expect($again)->toContain('Handled 0 crew member(s)');
        Event::assertDispatchedTimes(AdmissionRevoked::class, 1);
        Event::assertNotDispatched(AdmissionIssued::class);
    });

    it('works in either order with the backfill and ends with one ticket, one row and nobody told', function (): void {
        [$brand, $eventId] = crewMigrationWorld();
        $user = (string) Str::ulid();
        $team = Team::factory()->forEvent($eventId)->create();
        $a = crewMigrationShift($brand->id, $eventId, $user, $team)['ticket'];
        $b = crewMigrationShift($brand->id, $eventId, $user, $team)['ticket'];

        crewMigrationRun('staffing:backfill-crew-list');
        crewMigrationRun('admission:normalize-crew-tickets');
        crewMigrationRun('staffing:backfill-crew-list');

        $live = Admission::withoutBrandScope()->crew()->where('state', '<>', 'revoked')->get();
        expect($live)->toHaveCount(1)
            ->and($live->first()->valid_until)->toBeNull()
            ->and(Admission::withoutBrandScope()->count())->toBe(2)
            ->and(CrewMember::withoutBrandScope()->count())->toBe(1)
            ->and(CrewTeamMembership::withoutBrandScope()->count())->toBe(1)
            ->and([$a->id, $b->id])->toContain($live->first()->id);
    });
});
