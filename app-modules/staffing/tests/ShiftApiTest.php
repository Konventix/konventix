<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;

/**
 * The shifts of an event through the token API (#659): the console's shift
 * writes over the same Actions, with the same refusals. Helper names are
 * prefixed `staffingApi`.
 *
 * @return array<string, mixed>
 */
function staffingApiShiftBody(string $teamId, array $overrides = []): array
{
    return [
        'teamId' => $teamId, 'title' => 'Evening door', 'startsAt' => '2026-11-20T18:00:00', 'endsAt' => '2026-11-20T22:00:00',
        'roles' => [['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 2]],
        ...$overrides,
    ];
}

it('lists the shifts of an event by start, with roles and headcounts but no people', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event);
    app(ClaimShiftRole::class)->handle($made['role'], $member);

    $response = $this->getJson(staffingApiPath($event, 'shifts'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('meta.count', 1)
        ->assertJsonPath('data.0.id', $made['shift']->id)
        ->assertJsonPath('data.0.state', 'published')
        ->assertJsonPath('data.0.version', 1)
        ->assertJsonPath('data.0.filled', 1)
        ->assertJsonPath('data.0.required', 2)
        ->assertJsonPath('data.0.coverage', 'gap')
        ->assertJsonPath('data.0.startsAt', '2026-11-20T18:00:00+01:00')
        ->assertJsonPath('data.0.roles.0.name', 'Scanner')
        ->assertJsonPath('data.0.roles.0.filled', 1);

    expect($response->getContent())->not->toContain('Mia Crew')->not->toContain($member);
});

it('narrows the shift list to a team and a state', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $headers = apiHeaders($secret);
    $one = staffingApiPublishedShift($event);
    $two = staffingApiPublishedShift($event);
    app(CancelShift::class)->handle($two['shift'], null);

    $this->getJson(staffingApiPath($event, 'shifts?team='.$one['team']->id), $headers)->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $one['shift']->id);
    $this->getJson(staffingApiPath($event, 'shifts?state=cancelled'), $headers)->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $two['shift']->id);
    $this->getJson(staffingApiPath($event, 'shifts?state=published'), $headers)->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $one['shift']->id);
    $this->getJson(staffingApiPath($event, 'shifts?state=draft'), $headers)->assertJsonPath('meta.count', 0);
    $this->getJson(staffingApiPath($event, 'shifts?state=nonsense'), $headers)->assertStatus(422)->assertJsonValidationErrors('state');
});

it('pages the shift list with a cursor', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    staffingApiPublishedShift($event);
    staffingApiPublishedShift($event);

    $first = $this->getJson(staffingApiPath($event, 'shifts?limit=1'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 1);
    $next = $first->json('links.next');

    expect($next)->not->toBeNull();
    $this->getJson($next, apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('links.next', null);
});

it('keeps the filter and the page size on the next link', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $headers = apiHeaders($secret);
    staffingApiPublishedShift($event);
    staffingApiPublishedShift($event);
    app(CancelShift::class)->handle(staffingApiPublishedShift($event)['shift'], null);

    $next = $this->getJson(staffingApiPath($event, 'shifts?state=published&limit=1'), $headers)->assertOk()->json('links.next');

    expect($next)->toContain('state=published')->toContain('limit=1');
    $this->getJson($next, $headers)
        ->assertOk()
        ->assertJsonPath('meta.count', 1)
        ->assertJsonPath('data.0.state', 'published')
        ->assertJsonPath('links.next', null);
});

it('creates a draft shift with its roles and audits it', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $team = staffingApiPublishedShift($event)['team'];

    $this->postJson(staffingApiPath($event, 'shifts'), staffingApiShiftBody($team->id, ['title' => 'API shift']), apiHeaders($secret))
        ->assertCreated()
        ->assertJsonPath('data.title', 'API shift')
        ->assertJsonPath('data.state', 'draft')
        ->assertJsonPath('data.coverage', 'draft')
        ->assertJsonPath('data.roles.0.requiredHeadcount', 2);

    $shift = Shift::withoutBrandScope()->where('title', 'API shift')->sole();
    // The wall clock is the event's: 18:00 in Berlin is 17:00 UTC.
    expect($shift->published_at)->toBeNull()
        ->and($shift->starts_at->utc()->format('H:i'))->toBe('17:00')
        ->and(DB::table('audit_log_entries')->where('action', 'staffing.shift-created')->where('subject_id', $shift->id)->sole()->actor_type)->toBe('api_token');
});

it('validates a shift and refuses one outside the event', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $team = staffingApiPublishedShift($event)['team'];
    $headers = apiHeaders($secret);

    $this->postJson(staffingApiPath($event, 'shifts'), ['teamId' => $team->id], $headers)
        ->assertStatus(422)->assertJsonValidationErrors(['title', 'startsAt', 'endsAt', 'roles']);
    $this->postJson(staffingApiPath($event, 'shifts'), staffingApiShiftBody($team->id, ['roles' => [
        ['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1], ['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1],
    ]]), $headers)->assertStatus(422)->assertJsonValidationErrors('roles.1.name');
    $this->postJson(staffingApiPath($event, 'shifts'), staffingApiShiftBody($team->id, ['startsAt' => '2026-12-01T10:00:00', 'endsAt' => '2026-12-01T12:00:00']), $headers)
        ->assertStatus(422)->assertJsonValidationErrors('startsAt');

    expect(Shift::withoutBrandScope()->count())->toBe(1);
});

it('updates a shift at its version, and answers a stale version with 409', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $made = staffingApiPublishedShift($event);
    $headers = apiHeaders($secret);
    $role = $made['role'];
    $body = staffingApiShiftBody($made['team']->id, ['title' => 'Late door', 'version' => 1, 'roles' => [
        ['id' => $role->id, 'name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 3],
    ]]);

    $this->putJson(staffingApiPath($event, "shifts/{$made['shift']->id}"), $body, $headers)
        ->assertOk()->assertJsonPath('data.title', 'Late door')->assertJsonPath('data.version', 2)->assertJsonPath('data.required', 3);

    $this->putJson(staffingApiPath($event, "shifts/{$made['shift']->id}"), $body, $headers)
        ->assertStatus(409)->assertJsonPath('code', 'http_409');

    expect(staffingApiAudited())->toContain('staffing.shift-updated')
        ->and(ShiftRole::withoutBrandScope()->whereKey($role->id)->value('required_headcount'))->toBe(3);
});

it('refuses to take a role off a shift while people are on it', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event);
    app(ClaimShiftRole::class)->handle($made['role'], $member);

    $this->putJson(staffingApiPath($event, "shifts/{$made['shift']->id}"), staffingApiShiftBody($made['team']->id, ['version' => 1, 'roles' => []]), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors('roles');
});

it('publishes a draft shift, idempotently, and audits it once', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld();
    $headers = apiHeaders($secret);
    $summary = EventSummary::query()->where('event_id', $event->getKey())->sole();
    $team = app(CreateTeam::class)->handle($summary, 'Bar', null, false);
    $draft = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));

    $this->postJson(staffingApiPath($event, "shifts/{$draft->id}/publish"), [], $headers)->assertOk()->assertJsonPath('data.state', 'published');
    $this->postJson(staffingApiPath($event, "shifts/{$draft->id}/publish"), [], $headers)->assertOk()->assertJsonPath('data.state', 'published');

    expect(array_count_values(staffingApiAudited())['staffing.shift-published'])->toBe(1);
});

it('cancels a shift and releases everyone on it', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event);
    app(ClaimShiftRole::class)->handle($made['role'], $member);

    $this->postJson(staffingApiPath($event, "shifts/{$made['shift']->id}/cancel"), [], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.state', 'cancelled')->assertJsonPath('data.filled', 0);

    expect(staffingApiAudited())->toContain('staffing.shift-cancelled', 'staffing.released');

    // A cancelled shift is final.
    $this->postJson(staffingApiPath($event, "shifts/{$made['shift']->id}/publish"), [], apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors('shift');
});

it('refuses shift writes without manage-shifts', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld(['staffing.view-roster']);
    $made = staffingApiPublishedShift($event);
    $headers = apiHeaders($secret);

    $this->postJson(staffingApiPath($event, 'shifts'), staffingApiShiftBody($made['team']->id), $headers)->assertForbidden();
    $this->putJson(staffingApiPath($event, "shifts/{$made['shift']->id}"), staffingApiShiftBody($made['team']->id, ['version' => 1]), $headers)->assertForbidden();
    $this->postJson(staffingApiPath($event, "shifts/{$made['shift']->id}/publish"), [], $headers)->assertForbidden();
    $this->postJson(staffingApiPath($event, "shifts/{$made['shift']->id}/cancel"), [], $headers)->assertForbidden();
});

it('lets a planner without manage-shift-roles create a shift with no roles, not with roles', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld(['staffing.view-roster', 'staffing.manage-shifts']);
    $team = staffingApiPublishedShift($event)['team'];
    $headers = apiHeaders($secret);

    $this->postJson(staffingApiPath($event, 'shifts'), staffingApiShiftBody($team->id), $headers)->assertForbidden();
    $this->postJson(staffingApiPath($event, 'shifts'), staffingApiShiftBody($team->id, ['roles' => []]), $headers)->assertCreated();
});

it('answers 404 for a shift of another event or brand', function (): void {
    ['secret' => $secret, 'event' => $event, 'brand' => $brand] = staffingApiWorld();
    $headers = apiHeaders($secret);
    $mine = staffingApiPublishedShift($event);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('staffing', $other);
    $foreign = staffingApiPublishedShift(staffingPublishedEvent($other));
    app(BrandContext::class)->set($brand);

    $this->putJson(staffingApiPath($event, "shifts/{$foreign['shift']->id}"), staffingApiShiftBody($mine['team']->id, ['version' => 1]), $headers)->assertNotFound();
    $this->postJson(staffingApiPath($event, "shifts/{$foreign['shift']->id}/publish"), [], $headers)->assertNotFound();
    $this->postJson(staffingApiPath($event, "shifts/{$foreign['shift']->id}/cancel"), [], $headers)->assertNotFound();
    // A team of another event cannot take my shift.
    $this->postJson(staffingApiPath($event, 'shifts'), staffingApiShiftBody($foreign['team']->id), $headers)->assertNotFound();

    expect(Shift::withoutBrandScope()->whereKey($foreign['shift']->id)->value('cancelled_at'))->toBeNull();
});

it('writes nothing and audits nothing on a dry run', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event);
    app(ClaimShiftRole::class)->handle($made['role'], $member);
    $before = staffingApiAudited();
    $headers = apiHeaders($secret);

    $this->postJson(staffingApiPath($event, 'shifts?dryRun=true'), staffingApiShiftBody($made['team']->id), $headers)->assertCreated()->assertHeader('Konventix-Dry-Run', 'true');
    $this->postJson(staffingApiPath($event, "shifts/{$made['shift']->id}/cancel?dryRun=true"), [], $headers)->assertOk()->assertJsonPath('data.state', 'cancelled');

    expect(Shift::withoutBrandScope()->count())->toBe(1)
        ->and(Shift::withoutBrandScope()->whereKey($made['shift']->id)->value('cancelled_at'))->toBeNull()
        ->and(DB::table('assignments')->where('state', 'accepted')->count())->toBe(1)
        ->and(staffingApiAudited())->toBe($before);
});
