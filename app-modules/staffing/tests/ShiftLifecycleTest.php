<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\DeleteTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Actions\UpdateShift;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\AssignmentReleased;
use Konventix\Staffing\Events\ShiftCancelled;
use Konventix\Staffing\Events\ShiftChanged;
use Konventix\Staffing\Events\ShiftPublished;
use Konventix\Staffing\Exceptions\RoleHasAssignments;
use Konventix\Staffing\Exceptions\ShiftOutsideEventSpan;
use Konventix\Staffing\Exceptions\ShiftVersionConflict;
use Konventix\Staffing\Exceptions\TeamHasShifts;
use Konventix\Staffing\Models\Team;

it('creates a draft shift with its roles inside the event span', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', 'front-of-house', false);

    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));

    expect($shift->published_at)->toBeNull()
        ->and($shift->version)->toBe(1)
        ->and($shift->starts_at->setTimezone('Europe/Berlin')->format('H:i'))->toBe('18:00')
        ->and($shift->shiftRoles()->count())->toBe(1);
});

it('refuses a shift outside the event span', function (): void {
    // The span allows a day of slack either side (event ends 22 Nov 11:00 UTC), so the probe sits two days out.
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);

    expect(fn () => app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, '2026-11-24T10:00:00', '2026-11-24T12:00:00')))
        ->toThrow(ShiftOutsideEventSpan::class);
});

it('publishes once and refuses a stale version on update', function (): void {
    Event::fake([ShiftPublished::class, ShiftChanged::class]);
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));

    app(PublishShift::class)->handle($shift);
    app(PublishShift::class)->handle($shift->refresh());
    Event::assertDispatchedTimes(ShiftPublished::class, 1);

    $updated = app(UpdateShift::class)->handle($shift->refresh(), staffingInput($team->id, '2026-11-20T19:00:00', '2026-11-20T23:00:00'), expectedVersion: 1);
    expect($updated->version)->toBe(2);
    Event::assertDispatched(ShiftChanged::class);

    expect(fn () => app(UpdateShift::class)->handle($updated, staffingInput($team->id), expectedVersion: 1))
        ->toThrow(ShiftVersionConflict::class);
});

it('cancel releases every live assignment once and is idempotent', function (): void {
    Event::fake([AssignmentReleased::class, ShiftCancelled::class]);
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $role = $shift->shiftRoles()->firstOrFail();
    app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
    app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());

    app(CancelShift::class)->handle($shift->refresh(), actorUserId: null);
    app(CancelShift::class)->handle($shift->refresh(), actorUserId: null);

    Event::assertDispatchedTimes(AssignmentReleased::class, 2);
    Event::assertDispatched(AssignmentReleased::class, fn (AssignmentReleased $e): bool => $e->reason === 'shift_cancelled');
    Event::assertDispatchedTimes(ShiftCancelled::class, 1);
    expect($shift->refresh()->isCancelled())->toBeTrue()
        ->and($role->assignments()->where('state', AssignmentState::Released->value)->count())->toBe(2);
});

it('refuses shrinking a role below its filled count or removing it', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $role = $shift->shiftRoles()->firstOrFail();
    app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());

    expect(fn () => app(UpdateShift::class)->handle($shift->refresh(), staffingInput($team->id, roles: [['id' => $role->id, 'name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 0]]), 1))
        ->toThrow(RoleHasAssignments::class)
        ->and(fn () => app(UpdateShift::class)->handle($shift->refresh(), staffingInput($team->id, roles: []), 1))
        ->toThrow(RoleHasAssignments::class);
});

it('refuses deleting a team that has shifts', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));

    expect(fn () => app(DeleteTeam::class)->handle($team))->toThrow(TeamHasShifts::class);
});

it('refuses editing a cancelled shift', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    $cancelled = app(CancelShift::class)->handle($shift, actorUserId: null);
    $roleIds = $shift->shiftRoles()->pluck('id')->all();

    expect(fn () => app(UpdateShift::class)->handle($cancelled, staffingInput($team->id, '2026-11-20T19:00:00', '2026-11-20T23:00:00', roles: []), $cancelled->version))
        ->toThrow(RuntimeException::class, $shift->id);

    $after = $shift->refresh();
    expect($after->version)->toBe($cancelled->version)
        ->and($after->starts_at->setTimezone('Europe/Berlin')->format('H:i'))->toBe('18:00')
        ->and($after->shiftRoles()->pluck('id')->all())->toBe($roleIds);
});

it('announces a shift change in the brand of the edit even when the commit comes after the brand block', function (): void {
    $brand = $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    app(PublishShift::class)->handle($shift);
    $heard = [];
    Event::listen(ShiftChanged::class, function () use (&$heard): void {
        $heard[] = app(BrandContext::class)->current()?->getKey();
    });

    DB::transaction(function () use ($brand, $shift, $team): void {
        app(BrandContext::class)->withBrand($brand, fn () => app(UpdateShift::class)->handle($shift->refresh(), staffingInput($team->id, '2026-11-20T19:00:00', '2026-11-20T23:00:00'), expectedVersion: 1));
        app(BrandContext::class)->forget();
    });

    expect($heard)->toBe([$brand->getKey()]);
});

it('deletes an empty team and treats a second delete as done', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);

    app(DeleteTeam::class)->handle($team);
    app(DeleteTeam::class)->handle($team);

    expect(Team::withoutBrandScope()->whereKey($team->id)->exists())->toBeFalse();
});
