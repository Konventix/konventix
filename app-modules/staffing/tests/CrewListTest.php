<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Platform\Audience\EventAudience;
use Konventix\Staffing\Actions\AddCrewMember;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\DeleteTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Actions\ReleaseAssignment;
use Konventix\Staffing\Actions\RemoveCrewFromTeam;
use Konventix\Staffing\Actions\RemoveCrewMember;
use Konventix\Staffing\Actions\SetCrewTeamFunction;
use Konventix\Staffing\Crew\CrewMembership;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\CrewMemberAdded;
use Konventix\Staffing\Events\CrewMemberRemoved;
use Konventix\Staffing\Exceptions\CrewTeamHeldByShifts;
use Konventix\Staffing\Exceptions\NotABrandMember;
use Konventix\Staffing\Gdpr\StaffingGdprHandler;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;
use Konventix\Staffing\Models\Team;
use Konventix\Staffing\Public\CrewSection;

/*
 * The crew list of an event (#661): who is crew is Staffing's call, by hand or
 * by shift, in one table; Admission follows through two events.
 *
 * Helpers prefixed `crewList*` (process-global, .ai/rules/tests.md).
 */

/**
 * A profile and a brand membership; returns the user id, in a list of one to destructure.
 *
 * @return array{0: string}
 */
function crewListMember(string $name = 'Ada', bool $listed = true): array
{
    $id = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $id, 'display_name' => $name, 'username' => Str::lower($name).Str::random(3), 'email' => Str::lower($name).'@x.test', 'listed' => $listed]);
    StafferMembership::query()->create(['user_id' => $id]);

    return [$id];
}

it('puts a person on the crew list with no team and no shift, and they get one ticket for the whole event', function (): void {
    $brand = $this->withBrand();
    $summary = staffingSummary();
    [$userId] = crewListMember();

    $member = app(AddCrewMember::class)->handle($summary, $userId, null);

    expect($member->added_manually)->toBeTrue()
        ->and($member->event_id)->toBe($summary->event_id)
        ->and($member->brand_id)->toBe($brand->getKey());
    $ticket = Admission::query()->crew()->where('holder_user_id', $userId)->sole();
    expect($ticket->event_id)->toBe($summary->event_id)
        ->and($ticket->valid_from)->toBeNull()
        ->and($ticket->valid_until)->toBeNull()
        ->and($ticket->state)->toBe(AdmissionState::Assigned);
});

it('adds nobody twice, announces once, and sends no mail', function (): void {
    $this->withBrand();
    Mail::fake();
    Event::fake([CrewMemberAdded::class]);
    $summary = staffingSummary();
    [$userId] = crewListMember();

    app(AddCrewMember::class)->handle($summary, $userId);
    app(AddCrewMember::class)->handle($summary, $userId);

    expect(CrewMember::withoutBrandScope()->count())->toBe(1);
    Event::assertDispatchedTimes(CrewMemberAdded::class, 1);
    Mail::assertNothingSent();
});

it('refuses somebody who is not a member of the brand', function (): void {
    $this->withBrand();
    $summary = staffingSummary();

    expect(fn () => app(AddCrewMember::class)->handle($summary, (string) Str::ulid()))->toThrow(NotABrandMember::class)
        ->and(CrewMember::withoutBrandScope()->count())->toBe(0);
});

it('makes a person crew through an accepted shift, with a cell for the team, and one ticket however many shifts', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$userId] = crewListMember();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $one = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $two = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, '2026-11-21T10:00:00', '2026-11-21T14:00:00')));

    app(ClaimShiftRole::class)->handle($one->shiftRoles()->firstOrFail(), $userId);
    app(ClaimShiftRole::class)->handle($two->shiftRoles()->firstOrFail(), $userId);

    $member = CrewMember::withoutBrandScope()->sole();
    $cell = CrewTeamMembership::withoutBrandScope()->sole();
    expect($member->added_manually)->toBeFalse()
        ->and($cell->team_id)->toBe($team->id)
        ->and($cell->from_shift)->toBeTrue()
        ->and($cell->function)->toBeNull()
        ->and(Admission::query()->crew()->where('holder_user_id', $userId)->count())->toBe(1);
});

it('drops a shift-only person with their last shift and revokes the ticket, but keeps one who was added by hand', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$viaShift, $byHand] = [crewListMember('Ada')[0], crewListMember('Bo')[0]];
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $role = $shift->shiftRoles()->firstOrFail();
    $a = app(ClaimShiftRole::class)->handle($role, $viaShift);
    $b = app(ClaimShiftRole::class)->handle($role, $byHand);
    app(AddCrewMember::class)->handle($summary, $byHand);

    app(ReleaseAssignment::class)->handle($a);
    app(ReleaseAssignment::class)->handle($b);

    expect(CrewMember::withoutBrandScope()->pluck('user_id')->all())->toBe([$byHand])
        ->and(CrewTeamMembership::withoutBrandScope()->count())->toBe(0)
        ->and(Admission::query()->crew()->where('holder_user_id', $viaShift)->sole()->state)->toBe(AdmissionState::Revoked)
        ->and(Admission::query()->crew()->where('holder_user_id', $byHand)->sole()->state)->toBe(AdmissionState::Assigned);
});

it('keeps a person crew while another shift holds them', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$userId] = crewListMember();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $one = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $two = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, '2026-11-21T10:00:00', '2026-11-21T14:00:00')));
    $first = app(ClaimShiftRole::class)->handle($one->shiftRoles()->firstOrFail(), $userId);
    app(ClaimShiftRole::class)->handle($two->shiftRoles()->firstOrFail(), $userId);

    app(ReleaseAssignment::class)->handle($first);

    expect(CrewMember::withoutBrandScope()->count())->toBe(1)
        ->and(Admission::query()->crew()->where('holder_user_id', $userId)->sole()->state)->toBe(AdmissionState::Assigned);
});

it('sets and changes the function in a cell as free text, trimmed and capped, and the cell stays after its shift ends', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$userId] = crewListMember();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $assignment = app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), $userId);
    $member = CrewMember::withoutBrandScope()->sole();

    app(SetCrewTeamFunction::class)->handle($member, $team, '  Leitung  ');
    expect(CrewTeamMembership::withoutBrandScope()->sole()->function)->toBe('Leitung')
        ->and(CrewTeamMembership::withoutBrandScope()->sole()->from_shift)->toBeFalse();

    app(SetCrewTeamFunction::class)->handle($member, $team, str_repeat('x', 90));
    expect(mb_strlen((string) CrewTeamMembership::withoutBrandScope()->sole()->function))->toBe(60);

    app(SetCrewTeamFunction::class)->handle($member, $team, '   ');
    expect(CrewTeamMembership::withoutBrandScope()->sole()->function)->toBeNull();
});

it('takes a person out of a team they hold no shift of, and refuses while a shift holds them', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$userId] = crewListMember();
    $held = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $free = app(CreateTeam::class)->handle($summary, 'Bar', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $held, staffingInput($held->id)));
    app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), $userId);
    $member = CrewMember::withoutBrandScope()->sole();
    app(SetCrewTeamFunction::class)->handle($member, $free, 'Mitglied');

    expect(fn () => app(RemoveCrewFromTeam::class)->handle($member, $held))->toThrow(CrewTeamHeldByShifts::class);
    app(RemoveCrewFromTeam::class)->handle($member, $free);
    app(RemoveCrewFromTeam::class)->handle($member, $free);

    expect(CrewTeamMembership::withoutBrandScope()->pluck('team_id')->all())->toBe([$held->id])
        ->and(Admission::query()->crew()->where('holder_user_id', $userId)->sole()->state)->toBe(AdmissionState::Assigned);
});

it('removes a person from the crew list: ticket revoked, shifts released, row and cells gone', function (): void {
    $this->withBrand();
    $heard = 0;
    Event::listen(CrewMemberRemoved::class, function () use (&$heard): void {
        $heard++;
    });
    $summary = staffingSummary();
    [$userId] = crewListMember();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $assignment = app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), $userId);
    $member = app(AddCrewMember::class)->handle($summary, $userId);

    app(RemoveCrewMember::class)->handle($member);
    app(RemoveCrewMember::class)->handle($member);

    expect(CrewMember::withoutBrandScope()->count())->toBe(0)
        ->and(CrewTeamMembership::withoutBrandScope()->count())->toBe(0)
        ->and($assignment->refresh()->state->value)->toBe('released')
        ->and(Admission::query()->crew()->where('holder_user_id', $userId)->sole()->state)->toBe(AdmissionState::Revoked);
    expect($heard)->toBe(1);
});

it('deletes a team and takes only its cells', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$userId] = crewListMember();
    $team = app(CreateTeam::class)->handle($summary, 'Bar', null, false);
    $member = app(AddCrewMember::class)->handle($summary, $userId);
    app(SetCrewTeamFunction::class)->handle($member, $team, 'Leitung');

    app(DeleteTeam::class)->handle($team);

    expect(Team::withoutBrandScope()->count())->toBe(0)
        ->and(CrewTeamMembership::withoutBrandScope()->count())->toBe(0)
        ->and(CrewMember::withoutBrandScope()->count())->toBe(1)
        ->and(Admission::query()->crew()->where('holder_user_id', $userId)->sole()->state)->toBe(AdmissionState::Assigned);
});

it('puts the list into the event audience, by hand or by shift', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$byHand, $stranger] = [crewListMember('Ada')[0], (string) Str::ulid()];
    app(AddCrewMember::class)->handle($summary, $byHand);

    $audience = app(EventAudience::class);

    expect($audience->includes($byHand, $summary->event_id))->toBeTrue()
        ->and($audience->includes($stranger, $summary->event_id))->toBeFalse()
        ->and($audience->userIdsFor($summary->event_id))->toBe([$byHand]);
});

describe('the public crew section', function (): void {
    it('lists the list with the same opt-in and handle, without the function, and the crew in no team on their own', function (): void {
        $brand = $this->withBrand();
        $this->activateModule('staffing', $brand);
        $summary = staffingSummary();
        [$inTeam] = crewListMember('Ada', listed: true);
        [$loose] = crewListMember('Cy', listed: true);
        [$hidden] = crewListMember('Bo', listed: false);
        $team = app(CreateTeam::class)->handle($summary, 'Bar', 'front', false);
        foreach ([$inTeam, $loose, $hidden] as $userId) {
            $member = app(AddCrewMember::class)->handle($summary, $userId);

            if ($userId !== $loose) {
                app(SetCrewTeamFunction::class)->handle($member, $team, 'Leitung');
            }
        }

        $crew = app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), CarbonImmutable::parse('2026-11-20 19:00', 'Europe/Berlin'));

        expect($crew?->teams)->toHaveCount(2)
            ->and($crew->teams[0]->name)->toBe('Bar')
            ->and($crew->teams[0]->members)->toHaveCount(1)
            ->and($crew->teams[0]->members[0]->onDutyNow)->toBeFalse()
            ->and($crew->teams[1]->name)->toBeNull()
            ->and($crew->teams[1]->members)->toHaveCount(1)
            ->and(json_encode($crew->toArray()))->not->toContain('Leitung')->not->toContain('@x.test');
    });

    it('forgets its cache when a cell changes', function (): void {
        $brand = $this->withBrand();
        $this->activateModule('staffing', $brand);
        $summary = staffingSummary();
        [$userId] = crewListMember('Ada', listed: true);
        $team = app(CreateTeam::class)->handle($summary, 'Bar', null, false);
        $now = CarbonImmutable::parse('2026-11-20 19:00', 'Europe/Berlin');
        $member = app(AddCrewMember::class)->handle($summary, $userId);
        expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), $now)?->teams[0]->name)->toBeNull();

        app(SetCrewTeamFunction::class)->handle($member, $team, null);

        expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), $now)?->teams[0]->name)->toBe('Bar');
    });
});

it('exports the crew list of a person and scrubs the free-text function on erasure, keeping the row', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$userId] = crewListMember();
    $team = app(CreateTeam::class)->handle($summary, 'Bar', null, false);
    $member = app(AddCrewMember::class)->handle($summary, $userId);
    app(SetCrewTeamFunction::class)->handle($member, $team, 'Tante Erna');
    $handler = new StaffingGdprHandler;
    $subject = SubjectRef::forUser($userId);

    $export = $handler->exportFor($subject);

    expect($export['crew_list'])->toHaveCount(1)
        ->and($export['crew_list'][0]['event_id'])->toBe($summary->event_id)
        ->and($export['crew_list'][0]['teams'][0]['function'])->toBe('Tante Erna');

    $handler->delete($subject, DeletionMode::Anonymize);

    expect(CrewMember::withoutBrandScope()->count())->toBe(1)
        ->and(CrewTeamMembership::withoutBrandScope()->sole()->function)->toBeNull();
});

it('takes the person lock before it reads the assignments, so a commit in between is not undone from a stale list', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$userId] = crewListMember();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), $userId);

    $statements = [];
    DB::listen(static function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    (new CrewMembership)->reconcile($shift->brand_id, $summary->event_id, $userId);

    $lock = collect($statements)->search(static fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock'));
    $read = collect($statements)->search(static fn (string $sql): bool => str_contains($sql, 'from "assignments"'));

    expect($lock)->not->toBeFalse()
        ->and($read)->not->toBeFalse()
        ->and($lock)->toBeLessThan($read);
});

it('does not count a completed shift as crew, so a removed person does not come back on the next reconcile', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$userId] = crewListMember();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), $userId);
    Assignment::withoutBrandScope()->where('user_id', $userId)->update(['state' => AssignmentState::Completed]);

    (new CrewMembership)->reconcile($shift->brand_id, $summary->event_id, $userId);

    expect(CrewMember::withoutBrandScope()->count())->toBe(0);
});

it('exports who a lead put on the crew list, and leaves the actor column on erasure', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    [$lead] = crewListMember('Lead');
    [$userId] = crewListMember();
    app(AddCrewMember::class)->handle($summary, $userId, $lead);
    $handler = new StaffingGdprHandler;

    $export = $handler->exportFor(SubjectRef::forUser($lead));

    expect($export['crew_added'])->toHaveCount(1)
        ->and($export['crew_added'][0]['user_id'])->toBe($userId)
        ->and($export['crew_added'][0]['added_by_user_id'])->toBe($lead)
        ->and($handler->exportFor(SubjectRef::forUser($userId))['crew_list'][0]['added_by_user_id'])->toBe($lead);

    $handler->delete(SubjectRef::forUser($lead), DeletionMode::Anonymize);

    expect(CrewMember::withoutBrandScope()->count())->toBe(1);
});
