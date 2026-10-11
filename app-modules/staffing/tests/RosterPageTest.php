<?php

declare(strict_types=1);

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Data\RosterShiftData;
use Konventix\Staffing\Models\StafferProfile;

/**
 * The console roster board's read side (design §4.1, #130): one event's
 * shifts grouped by programme day, with coverage, the viewer's own chips
 * and the gaps/mine filters, scoped to the console's own operator.
 */
it('renders the roster with shifts grouped by day, coverage and the viewer\'s own chips', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', 'front', false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $role = $shift->shiftRoles()->firstOrFail();
    app(ClaimShiftRole::class)->handle($role, $admin->getKey());
    StafferProfile::query()->create(['id' => $admin->getKey(), 'display_name' => 'Ada', 'username' => 'ada', 'email' => 'ada@example.test']);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing")
        ->assertInertia(fn ($page) => $page->component('admin/staffing/Roster')
            ->where('roster.event.timezone', 'Europe/Berlin')
            ->where('roster.shifts.0.dayId', 'd1')
            ->where('roster.shifts.0.coverage', 'gap')
            ->where('roster.shifts.0.filled', 1)
            ->where('roster.shifts.0.required', 2)
            ->where('roster.shifts.0.roles.0.assignments.0.username', 'ada')
            ->where('roster.shifts.0.roles.0.assignments.0.mine', true)
            ->where('roster.summary.publishedShifts', 1)
            ->where('roster.can.manageShifts', true));
});

it('filters gaps only and mine, and 404s for a foreign event', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $full = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, roles: [['name' => 'Lead', 'admissionRole' => 'crew', 'requiredHeadcount' => 1]])));
    $gap = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, '2026-11-21T10:00:00', '2026-11-21T12:00:00')));
    app(ClaimShiftRole::class)->handle($full->shiftRoles()->firstOrFail(), $admin->getKey());
    $base = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing";

    $this->actingAs($admin)->get($base.'?gaps=1')
        ->assertInertia(fn ($page) => $page->has('roster.shifts', 1)->where('roster.shifts.0.id', $gap->id));
    $this->actingAs($admin)->get($base.'?mine=1')
        ->assertInertia(fn ($page) => $page->has('roster.shifts', 1)->where('roster.shifts.0.id', $full->id));

    $foreign = Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'rp-foreign']);
    $this->withBrand($foreign);
    $other = staffingSummary();
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/events/{$other->event_id}/staffing")->assertNotFound();
});

it('lists the event\'s teams with their shift counts', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', 'front', true);
    app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/teams";

    $this->actingAs($admin)->get($url)
        ->assertInertia(fn ($page) => $page->component('admin/staffing/Teams')
            ->where('event.id', $summary->event_id)
            ->where('teams.0.name', 'Entrance')
            ->where('teams.0.requiresApproval', true)
            ->where('teams.0.shiftCount', 1));
});

it('echoes only the filters that name a team or day the event has', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    $base = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing";

    $this->actingAs($admin)->get($base.'?team=nope&day=nope&gaps=1')
        ->assertInertia(fn ($page) => $page->where('filters.team', null)->where('filters.day', null)->where('filters.gaps', true));
    $this->actingAs($admin)->get($base.'?team='.$team->id.'&day=d1')
        ->assertInertia(fn ($page) => $page->where('filters.team', $team->id)->where('filters.day', 'd1'));
});

it('counts a published shift without roles as a gap, never as full', function (): void {
    expect(RosterShiftData::coverageOf('published', []))->toBe('gap')
        ->and(RosterShiftData::coverageOf('draft', []))->toBe('draft')
        ->and(RosterShiftData::coverageOf('cancelled', []))->toBe('cancelled');
});
