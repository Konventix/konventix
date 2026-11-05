<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Team;
use Laravel\Pennant\Feature;

/**
 * The teams of an event through the token API (#659): the console's team
 * writes over the same Actions, so the answers are the console's
 * (ADR-0073, ADR-0015). Helper names are prefixed `staffingApi`.
 */
it('lists the teams of an event with their shift counts', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $made = staffingApiPublishedShift($event);

    $this->getJson(staffingApiPath($event, 'teams'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('meta.count', 1)
        ->assertJsonPath('data.0.id', $made['team']->id)
        ->assertJsonPath('data.0.shiftCount', 1)
        ->assertJsonPath('data.0.requiresApproval', false);
});

it('creates a team and audits the token that did it', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();

    $this->postJson(staffingApiPath($event, 'teams'), ['name' => 'Entrance', 'area' => 'Hall 1', 'requiresApproval' => true], apiHeaders($secret))
        ->assertCreated()
        ->assertJsonPath('data.name', 'Entrance')
        ->assertJsonPath('data.area', 'Hall 1')
        ->assertJsonPath('data.requiresApproval', true)
        ->assertJsonPath('data.shiftCount', 0);

    $team = Team::withoutBrandScope()->where('name', 'Entrance')->sole();
    expect($team->event_id)->toBe($event->getKey());

    $entry = DB::table('audit_log_entries')->where('action', 'staffing.team-created')->sole();
    expect($entry->subject_id)->toBe($team->id)
        ->and($entry->actor_type)->toBe('api_token')
        ->and($entry->actor_user_id)->toBeNull();
});

it('refuses a team name the event already has, as a validation error', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $headers = apiHeaders($secret);

    $this->postJson(staffingApiPath($event, 'teams'), ['name' => 'Entrance', 'requiresApproval' => false], $headers)->assertCreated();
    $this->postJson(staffingApiPath($event, 'teams'), ['name' => 'Entrance', 'requiresApproval' => false], $headers)
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('name');

    expect(Team::withoutBrandScope()->count())->toBe(1);
});

it('validates a team', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();

    $this->postJson(staffingApiPath($event, 'teams'), ['area' => 'Hall 1'], apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['name', 'requiresApproval']);
});

it('updates a team and audits it', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $team = staffingApiPublishedShift($event)['team'];

    $this->putJson(staffingApiPath($event, "teams/{$team->id}"), ['name' => 'Renamed', 'area' => null, 'requiresApproval' => true], apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.name', 'Renamed')
        ->assertJsonPath('data.requiresApproval', true)
        ->assertJsonPath('data.shiftCount', 1);

    expect(staffingApiAudited())->toContain('staffing.team-updated');
});

it('deletes an empty team, and refuses one that has shifts', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $headers = apiHeaders($secret);
    $busy = staffingApiPublishedShift($event)['team'];
    $empty = app(CreateTeam::class)->handle(EventSummary::query()->where('event_id', $event->getKey())->sole(), 'Spare', null, false);

    $this->deleteJson(staffingApiPath($event, "teams/{$busy->id}"), [], $headers)
        ->assertStatus(409)->assertJsonPath('code', 'in_use');
    $this->deleteJson(staffingApiPath($event, "teams/{$empty->id}"), [], $headers)->assertNoContent();

    expect(Team::withoutBrandScope()->whereKey($empty->id)->exists())->toBeFalse()
        ->and(Team::withoutBrandScope()->whereKey($busy->id)->exists())->toBeTrue()
        ->and(staffingApiAudited())->toContain('staffing.team-deleted');
});

it('refuses every team write without manage-teams, and writes nothing', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld(['staffing.view-roster']);
    $team = staffingApiPublishedShift($event)['team'];
    $headers = apiHeaders($secret);

    $this->getJson(staffingApiPath($event, 'teams'), $headers)->assertOk();
    $this->postJson(staffingApiPath($event, 'teams'), ['name' => 'New', 'requiresApproval' => false], $headers)->assertForbidden()->assertJsonPath('code', 'forbidden');
    $this->putJson(staffingApiPath($event, "teams/{$team->id}"), ['name' => 'New', 'requiresApproval' => false], $headers)->assertForbidden();
    $this->deleteJson(staffingApiPath($event, "teams/{$team->id}"), [], $headers)->assertForbidden();

    expect(Team::withoutBrandScope()->pluck('name')->all())->toBe([$team->name]);
});

it('refuses reading without view-roster', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld(['staffing.manage-teams']);

    $this->getJson(staffingApiPath($event, 'teams'), apiHeaders($secret))->assertForbidden();
});

it('reads and writes nothing for a brand with Staffing switched off', function (): void {
    ['secret' => $secret, 'event' => $event, 'brand' => $brand] = staffingApiWorld();
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('staffing'));

    $this->getJson(staffingApiPath($event, 'teams'), apiHeaders($secret))->assertForbidden();
    $this->postJson(staffingApiPath($event, 'teams'), ['name' => 'New', 'requiresApproval' => false], apiHeaders($secret))->assertForbidden();
});

it('answers 404 for an event or team of another brand or event', function (): void {
    ['secret' => $secret, 'event' => $event, 'brand' => $brand] = staffingApiWorld();
    $headers = apiHeaders($secret);
    $mine = staffingApiPublishedShift($event)['team'];

    // Another brand of the same operator, with its own event and team.
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('staffing', $other);
    $foreignEvent = staffingPublishedEvent($other);
    $foreignTeam = staffingApiPublishedShift($foreignEvent)['team'];
    app(BrandContext::class)->set($brand);

    // The foreign event under my brand, and the foreign team under my event.
    $this->getJson(staffingApiPath($foreignEvent, 'teams'), $headers)->assertNotFound();
    $this->postJson(staffingApiPath($foreignEvent, 'teams'), ['name' => 'X', 'requiresApproval' => false], $headers)->assertNotFound();
    $this->putJson(staffingApiPath($event, "teams/{$foreignTeam->id}"), ['name' => 'X', 'requiresApproval' => false], $headers)->assertNotFound();
    $this->deleteJson(staffingApiPath($event, "teams/{$foreignTeam->id}"), [], $headers)->assertNotFound();
    // Their own path works for the token (same operator), and mine is untouched.
    $this->getJson(staffingApiPath($foreignEvent, 'teams', 'other'), $headers)->assertOk()->assertJsonPath('data.0.id', $foreignTeam->id);

    expect(Team::withoutBrandScope()->whereKey($mine->id)->value('name'))->toBe($mine->name);
});

it('writes nothing and audits nothing on a dry run', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $headers = apiHeaders($secret);

    $this->postJson(staffingApiPath($event, 'teams').'?dryRun=true', ['name' => 'Dry', 'requiresApproval' => false], $headers)
        ->assertCreated()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.name', 'Dry');

    expect(Team::withoutBrandScope()->count())->toBe(0)
        ->and(staffingApiAudited())->toBe([]);

    // A clash inside a dry run is still a clean 422, not a poisoned transaction.
    $this->postJson(staffingApiPath($event, 'teams'), ['name' => 'Dry', 'requiresApproval' => false], $headers)->assertCreated();
    $this->postJson(staffingApiPath($event, 'teams').'?dryRun=true', ['name' => 'Dry', 'requiresApproval' => false], $headers)->assertStatus(422);
});
