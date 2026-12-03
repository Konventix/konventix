<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Staffing\Actions\AssignShiftRole;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Data\RosterShiftData;
use Konventix\Staffing\Models\StafferMembership;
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

it('derives coverage full, pending, gap, draft and cancelled and sums the summary over live shifts only', function (): void {
    // Before the first shift: the summary's next shift reads the clock, and the event day has passed (SX31).
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $open = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $gated = app(CreateTeam::class)->handle($summary, 'Bar', null, true);
    $one = [['name' => 'Lead', 'admissionRole' => 'crew', 'requiredHeadcount' => 1]];
    $publish = fn ($team, string $start, string $end) => app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, $start, $end, $one)));

    $full = $publish($open, '2026-11-20T16:00:00', '2026-11-20T17:00:00');
    $pending = $publish($gated, '2026-11-20T17:00:00', '2026-11-20T18:00:00');
    $gap = $publish($open, '2026-11-20T18:00:00', '2026-11-20T19:00:00');
    $cancelled = $publish($open, '2026-11-20T19:00:00', '2026-11-20T20:00:00');
    $draft = app(CreateShift::class)->handle($summary, $open, staffingInput($open->id, '2026-11-20T20:00:00', '2026-11-20T21:00:00', $one));
    app(ClaimShiftRole::class)->handle($full->shiftRoles()->firstOrFail(), $admin->getKey());
    app(ClaimShiftRole::class)->handle($pending->shiftRoles()->firstOrFail(), (string) Str::ulid());
    app(ClaimShiftRole::class)->handle($cancelled->shiftRoles()->firstOrFail(), (string) Str::ulid());
    app(CancelShift::class)->handle($cancelled->refresh(), actorUserId: null);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing")
        ->assertInertia(fn ($page) => $page
            ->where('roster.shifts', fn ($shifts): bool => collect($shifts)->pluck('coverage', 'id')->all() === [
                $full->id => 'full', $pending->id => 'pending', $gap->id => 'gap', $cancelled->id => 'cancelled', $draft->id => 'draft',
            ])
            ->where('roster.summary.publishedShifts', 3)
            ->where('roster.summary.filled', 1)
            ->where('roster.summary.required', 3)
            ->where('roster.summary.openOffers', 1)
            ->where('roster.summary.nextShift.title', 'Evening door'));
});

it('names who placed an assignment and puts a 00:30 shift on the day it starts in the event clock', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    // 00:30 Berlin on the 21st is still the 20th in UTC: the day follows the event clock.
    $night = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, '2026-11-21T00:30:00', '2026-11-21T02:00:00')));
    $person = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $admin->getKey(), 'display_name' => 'Lead Ada', 'username' => 'lead', 'email' => 'lead@example.test']);
    StafferProfile::query()->create(['id' => $person, 'display_name' => 'Grace', 'username' => 'grace', 'email' => 'grace@example.test']);
    StafferMembership::query()->create(['user_id' => $person]);
    app(AssignShiftRole::class)->handle($night->shiftRoles()->firstOrFail(), $person, $admin->getKey());

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing")
        ->assertInertia(fn ($page) => $page
            ->where('roster.shifts.0.dayId', 'd2')
            ->where('roster.shifts.0.roles.0.assignments.0.assignedByName', 'Lead Ada')
            ->where('roster.shifts.0.roles.0.assignments.0.mine', false));
});
