<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;

/**
 * The crew list on the token API (#661), modelled on the planning endpoints of
 * #659: the console's Actions, `view-roster` to read, `manage-assignments` to
 * write, the token named in the audit, nothing sent to the person.
 */
it('adds a member with no team and no shift, lists the matrix, and the ticket exists', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $headers = apiHeaders($secret);
    $team = staffingApiPublishedShift($event)['team'];

    $this->postJson(staffingApiPath($event, 'crew'), ['userId' => $member], $headers)
        ->assertCreated()
        ->assertJsonPath('data.userId', $member)
        ->assertJsonPath('data.displayName', 'Mia Crew')
        ->assertJsonPath('data.addedManually', true)
        ->assertJsonPath('data.cells', []);

    $this->getJson(staffingApiPath($event, 'crew'), $headers)
        ->assertOk()
        ->assertJsonPath('data.teams.0.id', $team->id)
        ->assertJsonPath('data.members.0.userId', $member)
        ->assertJsonMissingPath('data.members.0.email');

    expect(Admission::withoutBrandScope()->crew()->where('holder_user_id', $member)->sole()->state)->toBe(AdmissionState::Assigned);
    $entry = DB::table('audit_log_entries')->where('action', 'staffing.crew-added')->sole();
    expect($entry->actor_type)->toBe('api_token');
});

it('refuses a stranger as a validation error', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();

    $this->postJson(staffingApiPath($event, 'crew'), ['userId' => (string) Str::ulid()], apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors('userId');
});

it('lets a reader read the list and refuses its writes without manage-assignments', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld(['staffing.view-roster']);

    $this->getJson(staffingApiPath($event, 'crew'), apiHeaders($secret))->assertOk();
    $this->postJson(staffingApiPath($event, 'crew'), ['userId' => $member], apiHeaders($secret))->assertForbidden();
    expect(CrewMember::withoutBrandScope()->count())->toBe(0);
});

it('sets and clears a function, then removes the person', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $headers = apiHeaders($secret);
    $team = staffingApiPublishedShift($event)['team'];
    $id = $this->postJson(staffingApiPath($event, 'crew'), ['userId' => $member], $headers)->json('data.id');

    $this->putJson(staffingApiPath($event, "crew/{$id}/teams/{$team->id}"), ['function' => 'Leitung'], $headers)
        ->assertOk()->assertJsonPath('data.cells.0.function', 'Leitung')->assertJsonPath('data.cells.0.teamId', $team->id);
    $this->putJson(staffingApiPath($event, "crew/{$id}/teams/{$team->id}"), ['function' => str_repeat('x', 61)], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('function');
    $this->deleteJson(staffingApiPath($event, "crew/{$id}/teams/{$team->id}"), [], $headers)->assertOk()->assertJsonPath('data.cells', []);
    $this->deleteJson(staffingApiPath($event, "crew/{$id}"), [], $headers)->assertNoContent();

    expect(CrewMember::withoutBrandScope()->count())->toBe(0)
        ->and(CrewTeamMembership::withoutBrandScope()->count())->toBe(0)
        ->and(Admission::withoutBrandScope()->crew()->sole()->state)->toBe(AdmissionState::Revoked)
        ->and(staffingApiAudited())->toContain('staffing.crew-added', 'staffing.crew-team-set', 'staffing.crew-team-removed', 'staffing.crew-removed');
});

it('refuses to empty a team cell a shift holds, as a validation error', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $headers = apiHeaders($secret);
    $made = staffingApiPublishedShift($event);
    $this->postJson(staffingApiPath($event, "roles/{$made['role']->id}:assign"), ['userId' => $member], $headers)->assertCreated();
    $id = CrewMember::withoutBrandScope()->sole()->id;

    $this->deleteJson(staffingApiPath($event, "crew/{$id}/teams/{$made['team']->id}"), [], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('teamId');
});

it('does not find a row of another event, or an event of another brand', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $headers = apiHeaders($secret);
    $id = $this->postJson(staffingApiPath($event, 'crew'), ['userId' => $member], $headers)->json('data.id');

    $this->deleteJson(apiUrl('brands/sxlan/events/'.Str::ulid()."/staffing/crew/{$id}"), [], $headers)->assertNotFound();
    $this->getJson(staffingApiPath($event, 'crew', 'nobody'), $headers)->assertNotFound();
    expect(CrewMember::withoutBrandScope()->count())->toBe(1);
});

it('offers the crew tools, the read as a personal-data read', function (): void {
    $specs = collect(app(McpToolRegistry::class)->all())->where('module', 'staffing')->keyBy('name');

    expect($specs->keys()->filter(fn ($name) => str_contains($name, 'crew'))->sort()->values()->all())->toBe([
        'add_staffing_crew_member', 'get_staffing_crew', 'remove_staffing_crew_from_team', 'remove_staffing_crew_member', 'set_staffing_crew_function', 'set_staffing_crew_seat',
    ])->and($specs['get_staffing_crew']->personalData)->toBeTrue()
        ->and($specs['remove_staffing_crew_member']->destructive)->toBeTrue();
});
