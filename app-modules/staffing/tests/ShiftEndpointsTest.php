<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;

/**
 * The console's shift writes (#130, design §4.3, §4.6): create a draft with
 * its roles, edit under the optimistic lock, publish, cancel — plus the two
 * refusals every console route owes, 403 without the capability and 404
 * outside the scope.
 */
it('creates a draft shift with its roles', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts", staffingInput($team->id)->toArray())
        ->assertRedirect()->assertSessionHasNoErrors();

    $shift = Shift::withoutBrandScope()->where('event_id', $summary->event_id)->sole();
    expect($shift->brand_id)->toBe($brand->getKey())
        ->and($shift->isPublished())->toBeFalse()
        ->and($shift->shiftRoles()->withoutGlobalScopes()->pluck('name')->all())->toBe(['Scanner']);
});

it('refuses a shift outside the event span', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts", staffingInput($team->id, '2026-12-01T10:00:00', '2026-12-01T12:00:00')->toArray())
        ->assertSessionHasErrors('startsAt');
    expect(Shift::withoutBrandScope()->count())->toBe(0);
});

it('refuses two roles of one name', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $roles = [['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1], ['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1]];

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts", staffingInput($team->id, roles: $roles)->toArray())
        ->assertSessionHasErrors('roles.1.name');
    expect(Shift::withoutBrandScope()->count())->toBe(0);
});

it('updates a shift at the current version and refuses a stale one', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts/{$shift->id}";
    $body = [...staffingInput($team->id, '2026-11-21T10:00:00', '2026-11-21T12:00:00')->toArray(), 'version' => $shift->version];

    $this->actingAs($admin)->put($url, $body)->assertRedirect()->assertSessionHasNoErrors();
    expect($shift->refresh()->starts_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'))->toBe('2026-11-21 10:00');

    $this->actingAs($admin)->put($url, [...$body, 'title' => 'Late door'])->assertSessionHasErrors('version');
    expect($shift->refresh()->title)->toBe('Evening door');
});

it('answers a role-name swap the unique index refuses with an error on roles', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, roles: [
        ['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1],
        ['name' => 'Runner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1],
    ]));
    [$scanner, $runner] = [$shift->shiftRoles()->where('name', 'Scanner')->firstOrFail(), $shift->shiftRoles()->where('name', 'Runner')->firstOrFail()];
    $body = [...staffingInput($team->id, roles: [
        ['id' => $scanner->id, 'name' => 'Runner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1],
        ['id' => $runner->id, 'name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1],
    ])->toArray(), 'version' => $shift->version];

    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts/{$shift->id}", $body)
        ->assertSessionHasErrors('roles');
    expect($scanner->refresh()->name)->toBe('Scanner');
});

it('refuses to drop a role somebody holds', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), (string) Str::ulid());
    $body = [...staffingInput($team->id, roles: [])->toArray(), 'version' => $shift->version];

    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts/{$shift->id}", $body)
        ->assertSessionHasErrors('roles');
    expect(ShiftRole::withoutBrandScope()->where('shift_id', $shift->id)->count())->toBe(1);
});

it('publishes a draft shift', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts/{$shift->id}/publish")
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($shift->refresh()->isPublished())->toBeTrue();
});

it('cancels a shift and releases the people on it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $assignment = app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), (string) Str::ulid());

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts/{$shift->id}/cancel")
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($shift->refresh()->isCancelled())->toBeTrue()
        ->and($assignment->refresh()->state)->toBe(AssignmentState::Released);

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts/{$shift->id}/publish")
        ->assertSessionHasErrors('shift');
});

it('403s on every write route without the capability', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand, ['platform.access-admin']);
    $summary = staffingSummary();
    $id = (string) Str::ulid();
    $base = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing";

    $this->actingAs($admin);
    $this->post("{$base}/teams")->assertForbidden();
    $this->put("{$base}/teams/{$id}")->assertForbidden();
    $this->delete("{$base}/teams/{$id}")->assertForbidden();
    $this->post("{$base}/shifts")->assertForbidden();
    $this->put("{$base}/shifts/{$id}")->assertForbidden();
    $this->post("{$base}/shifts/{$id}/publish")->assertForbidden();
    $this->post("{$base}/shifts/{$id}/cancel")->assertForbidden();
    $this->post("{$base}/roles/{$id}/assign")->assertForbidden();
    $this->post("{$base}/roles/{$id}/take")->assertForbidden();
    $this->post("{$base}/assignments/{$id}/confirm")->assertForbidden();
    $this->post("{$base}/assignments/{$id}/decline")->assertForbidden();
    $this->post("{$base}/assignments/{$id}/release")->assertForbidden();
    $this->get("{$base}/members?search=a")->assertForbidden();
});

it('404s for a shift of a foreign event', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'se-foreign']);
    $this->activateModule('staffing', $foreign);
    $this->withBrand($foreign);
    $other = staffingSummary();
    $team = app(CreateTeam::class)->handle($other, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($other, $team, staffingInput($team->id));
    $base = "http://{$operator->admin_host}/admin/events/{$other->event_id}/staffing";

    $this->actingAs($admin);
    $this->post("{$base}/shifts", staffingInput($team->id)->toArray())->assertNotFound();
    $this->put("{$base}/shifts/{$shift->id}", [...staffingInput($team->id)->toArray(), 'version' => 1])->assertNotFound();
    $this->post("{$base}/shifts/{$shift->id}/publish")->assertNotFound();
    $this->post("{$base}/shifts/{$shift->id}/cancel")->assertNotFound();
    expect($shift->refresh()->isPublished())->toBeFalse()
        ->and(Shift::withoutBrandScope()->count())->toBe(1);
});

// Spec §5: `manage-shift-roles` gates the roles list inside the editor. A
// shift planner without it moves and renames shifts but leaves roles alone.
it('needs manage-shift-roles to create a shift with roles', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $planner] = staffingConsoleOperator($brand, ['platform.access-admin', 'staffing.view-roster', 'staffing.manage-shifts']);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts";

    $this->actingAs($planner)->post($url, staffingInput($team->id)->toArray())->assertForbidden();
    expect(Shift::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($planner)->post($url, staffingInput($team->id, roles: [])->toArray())
        ->assertRedirect()->assertSessionHasNoErrors();
    expect(Shift::withoutBrandScope()->count())->toBe(1);
});

it('lets a planner without manage-shift-roles edit a shift only while its roles stay as stored', function (array $permissions, bool $mayChangeRoles): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $planner] = staffingConsoleOperator($brand, ['platform.access-admin', 'staffing.view-roster', ...$permissions]);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    $role = $shift->shiftRoles()->withoutGlobalScopes()->firstOrFail();
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts/{$shift->id}";
    $stored = ['id' => $role->id, 'name' => $role->name, 'admissionRole' => $role->admission_role, 'requiredHeadcount' => $role->required_headcount];
    $body = static fn (int $version, array $roles): array => [
        ...staffingInput($team->id, '2026-11-21T10:00:00', '2026-11-21T12:00:00')->toArray(),
        'title' => 'Moved door',
        'roles' => $roles,
        'version' => $version,
    ];

    $this->actingAs($planner)->put($url, $body($shift->version, [$stored]))->assertRedirect()->assertSessionHasNoErrors();
    expect($shift->refresh()->title)->toBe('Moved door');

    $changed = $this->actingAs($planner)->put($url, $body($shift->version, [[...$stored, 'requiredHeadcount' => 5]]));
    $mayChangeRoles ? $changed->assertRedirect()->assertSessionHasNoErrors() : $changed->assertForbidden();

    $added = $this->actingAs($planner)->put($url, $body($shift->refresh()->version, [
        ...$shift->shiftRoles()->withoutGlobalScopes()->get()->map(fn ($r): array => ['id' => $r->id, 'name' => $r->name, 'admissionRole' => $r->admission_role, 'requiredHeadcount' => $r->required_headcount])->all(),
        ['name' => 'Runner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1],
    ]));
    $mayChangeRoles ? $added->assertRedirect()->assertSessionHasNoErrors() : $added->assertForbidden();

    expect($shift->shiftRoles()->withoutGlobalScopes()->orderBy('name')->pluck('required_headcount', 'name')->all())
        ->toBe($mayChangeRoles ? ['Runner' => 1, 'Scanner' => 5] : ['Scanner' => $role->required_headcount]);
})->with([
    'without manage-shift-roles' => [['staffing.manage-shifts'], false],
    'with manage-shift-roles' => [['staffing.manage-shifts', 'staffing.manage-shift-roles'], true],
]);

// Addendum §8 #4: the capability is the Action's `authorize()`, checked
// before the version that `handle()` compares under the lock.
it('answers the missing manage-shift-roles capability before a stale version', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $planner] = staffingConsoleOperator($brand, ['platform.access-admin', 'staffing.view-roster', 'staffing.manage-shifts']);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    $role = $shift->shiftRoles()->withoutGlobalScopes()->firstOrFail();
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts/{$shift->id}";
    $body = [...staffingInput($team->id, roles: [['name' => 'Runner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1]])->toArray(), 'version' => $shift->version + 1];
    $stored = ['id' => $role->id, 'name' => $role->name, 'admissionRole' => $role->admission_role, 'requiredHeadcount' => $role->required_headcount];

    // Roles changed, no capability: 403 whatever the version says.
    $this->actingAs($planner)->put($url, $body)->assertForbidden();
    $this->actingAs($planner)->put($url, [...$body, 'version' => $shift->version])->assertForbidden();

    // Roles as stored, stale version: still the version error.
    $this->actingAs($planner)->put($url, [...staffingInput($team->id, roles: [$stored])->toArray(), 'version' => $shift->version + 1])
        ->assertSessionHasErrors('version');
});

it('refuses a role id the shift does not hold instead of re-creating it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    $body = [...staffingInput($team->id, roles: [
        ['id' => (string) Str::ulid(), 'name' => 'Ghost', 'admissionRole' => 'crew', 'requiredHeadcount' => 1],
    ])->toArray(), 'version' => $shift->version];

    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts/{$shift->id}", $body)
        ->assertSessionHasErrors('version');
    expect($shift->shiftRoles()->withoutGlobalScopes()->pluck('name')->all())->toBe(['Scanner'])
        ->and($shift->refresh()->version)->toBe(1);
});

it('answers a move into a team that is gone with an error on the team, not a 500', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $target = app(CreateTeam::class)->handle($summary, 'Bar', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/shifts/{$shift->id}";
    $body = [...staffingInput($target->id)->toArray(), 'version' => $shift->version];

    $target->delete();

    $this->actingAs($admin)->put($url, $body)->assertSessionHasErrors('teamId');
    expect($shift->refresh()->team_id)->toBe($team->id)
        ->and($shift->version)->toBe(1);
});
