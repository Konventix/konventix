<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Staffing\Actions\AddCrewMember;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;

/**
 * The crew matrix in the console (#661): the page, and the writes behind it.
 * Reading is `view-roster`, every write `manage-assignments`.
 */
function crewEndpointsMember(string $name = 'Ada'): string
{
    $id = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $id, 'display_name' => $name, 'username' => Str::lower($name), 'email' => Str::lower($name).'@x.test']);
    StafferMembership::query()->create(['user_id' => $id]);

    return $id;
}

it('renders the matrix with teams as columns and people as rows, and no email', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Bar', null, false);
    $userId = crewEndpointsMember('Ada');
    $member = app(AddCrewMember::class)->handle($summary, $userId);
    CrewTeamMembership::query()->create(['crew_member_id' => $member->id, 'team_id' => $team->id, 'function' => 'Leitung', 'from_shift' => false]);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/crew")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/staffing/Crew')
            ->has('teams', 1)
            ->where('teams.0.crewCount', 1)
            ->has('members', 1)
            ->where('members.0.displayName', 'Ada')
            ->where('members.0.addedManually', true)
            ->where('members.0.cells.0.function', 'Leitung')
            ->where('canManageCrew', true)
            ->missing('members.0.email'));
});

it('works for an event without any team or shift', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    app(AddCrewMember::class)->handle($summary, crewEndpointsMember());

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/crew")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('teams', 0)->has('members', 1)->where('members.0.cells', []));
});

it('adds, sets a function, empties a cell and removes, each with its refusal', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Bar', null, false);
    $userId = crewEndpointsMember();
    $base = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/crew";

    $this->actingAs($admin)->post($base, ['userId' => (string) Str::ulid()])->assertSessionHasErrors('userId');
    $this->actingAs($admin)->post($base, ['userId' => $userId])->assertRedirect()->assertSessionHasNoErrors();
    $member = CrewMember::withoutBrandScope()->sole();
    expect(Admission::withoutBrandScope()->crew()->where('holder_user_id', $userId)->sole()->state)->toBe(AdmissionState::Assigned);

    $this->actingAs($admin)->put("{$base}/{$member->id}/teams/{$team->id}", ['function' => 'Vertreter'])->assertRedirect()->assertSessionHasNoErrors();
    expect(CrewTeamMembership::withoutBrandScope()->sole()->function)->toBe('Vertreter');
    $this->actingAs($admin)->put("{$base}/{$member->id}/teams/{$team->id}", ['function' => str_repeat('x', 61)])->assertSessionHasErrors('function');

    $this->actingAs($admin)->delete("{$base}/{$member->id}/teams/{$team->id}")->assertRedirect()->assertSessionHasNoErrors();
    expect(CrewTeamMembership::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($admin)->delete("{$base}/{$member->id}")->assertRedirect()->assertSessionHasNoErrors();
    expect(CrewMember::withoutBrandScope()->count())->toBe(0)
        ->and(Admission::withoutBrandScope()->crew()->where('holder_user_id', $userId)->sole()->state)->toBe(AdmissionState::Revoked);
});

it('is 404 for a row or a team of another event, and 403 for a write without manage-assignments', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    [, $reader] = staffingConsoleOperator($brand, ['platform.access-admin', 'staffing.view-roster'], $operator);
    $summary = staffingSummary();
    $other = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Bar', null, false);
    $member = app(AddCrewMember::class)->handle($summary, crewEndpointsMember());
    $url = "http://{$operator->admin_host}/admin/events";

    $this->actingAs($admin)->put("{$url}/{$other->event_id}/staffing/crew/{$member->id}/teams/{$team->id}", ['function' => 'x'])->assertNotFound();
    $this->actingAs($admin)->delete("{$url}/{$other->event_id}/staffing/crew/{$member->id}")->assertNotFound();
    $this->actingAs($reader)->get("{$url}/{$summary->event_id}/staffing/crew")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canManageCrew', false));
    $this->actingAs($reader)->delete("{$url}/{$summary->event_id}/staffing/crew/{$member->id}")->assertForbidden();
    expect(CrewMember::withoutBrandScope()->count())->toBe(1);
});
