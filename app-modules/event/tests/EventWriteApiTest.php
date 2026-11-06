<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Event\Support\ConfirmedEventName;
use Konventix\Platform\Models\Brand;

/**
 * The event writes of the token API (#750, D-V1-18): the console's own Actions
 * behind `events`, their lifecycle colons, the hub layout and the venue writes.
 * Helper names are prefixed `eventWriteApi`.
 */

/**
 * A token holding exactly $permissions, for the brand `sxlan` (created once).
 * Called twice in a test it yields a second token of the same operator.
 *
 * @param  list<string>|null  $permissions
 * @return array<string, string>
 */
function eventWriteApiHeaders(?array $permissions = null): array
{
    [$operator, , $secret] = apiTokenFor($permissions ?? [
        'event.view-events', 'event.create-event', 'event.update-event', 'event.publish-event', 'event.cancel-event',
        'event.archive-event', 'event.view-venues', 'event.manage-venues',
    ]);
    Brand::query()->where('slug', 'sxlan')->exists()
        || Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    return apiHeaders($secret);
}

/** @return array<string, mixed> */
function eventWriteApiBody(array $overrides = []): array
{
    return [
        'name' => 'SX31', 'slug' => 'sx31', 'description' => 'LAN', 'startsAt' => '2099-11-20 18:00', 'endsAt' => '2099-11-22 14:00',
        'timezone' => 'Europe/Berlin', 'visibility' => 'public', 'reentryPolicy' => 'unlimited', ...$overrides,
    ];
}

function eventWriteApiCreate(mixed $test, array $headers, array $overrides = []): string
{
    return $test->postJson(apiUrl('brands/sxlan/events'), eventWriteApiBody($overrides), $headers)->assertCreated()->json('data.id');
}

/** An event moved to `$state` directly, the way a long-running one would be. */
function eventWriteApiMoveTo(string $id, string $state, array $more = []): void
{
    DB::table('events')->where('id', $id)->update(['state' => $state, ...$more]);
}

/** @return list<string> the audit actions that name the event, oldest first */
function eventWriteApiAudited(string $subjectId): array
{
    return DB::table('audit_log_entries')->where('subject_id', $subjectId)->orderBy('id')->pluck('action')->all();
}

it('creates an event as a draft from the console\'s wall clock and audits the token', function (): void {
    $headers = eventWriteApiHeaders();

    $id = $this->postJson(apiUrl('brands/sxlan/events'), eventWriteApiBody(['days' => [['date' => '2099-11-20', 'label' => 'Friday']]]), $headers)
        ->assertCreated()
        ->assertJsonPath('data.state', 'draft')
        ->assertJsonPath('data.startsAt', '2099-11-20T18:00:00+01:00')
        ->assertJsonPath('data.timezone', 'Europe/Berlin')
        ->json('data.id');

    expect(DB::table('event_days')->where('event_id', $id)->count())->toBe(1);

    $entry = DB::table('audit_log_entries')->where('subject_id', $id)->where('action', 'event.created')->sole();
    expect($entry->actor_type)->toBe('api_token')->and($entry->actor_user_id)->toBeNull();
});

it('refuses an event time that is not the console\'s wall clock', function (): void {
    $headers = eventWriteApiHeaders();

    $this->postJson(apiUrl('brands/sxlan/events'), eventWriteApiBody(['startsAt' => '20.12.2099 6PM']), $headers)
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    expect(Event::withoutGlobalScopes()->count())->toBe(0);
});

it('updates the details by id or slug, keeps the days when the key is absent and audits each update', function (): void {
    $headers = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $headers, ['days' => [['date' => '2099-11-20']]]);

    $this->putJson(apiUrl("brands/sxlan/events/{$id}"), eventWriteApiBody(['name' => 'SX31 Reloaded']), $headers)
        ->assertOk()->assertJsonPath('data.name', 'SX31 Reloaded');
    $this->putJson(apiUrl('brands/sxlan/events/slug:sx31'), eventWriteApiBody(['description' => 'New']), $headers)
        ->assertOk()->assertJsonPath('data.description', 'New');

    expect(DB::table('event_days')->where('event_id', $id)->count())->toBe(1)
        ->and(eventWriteApiAudited($id))->toBe(['event.created', 'event.updated', 'event.updated']);
    expect(DB::table('audit_log_entries')->where('subject_id', $id)->where('action', 'event.updated')->pluck('actor_type')->unique()->all())->toBe(['api_token']);
});

it('refuses the writes without their capability', function (): void {
    $full = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $full);
    $viewOnly = eventWriteApiHeaders(['event.view-events']);

    $this->postJson(apiUrl('brands/sxlan/events'), eventWriteApiBody(['slug' => 'other']), $viewOnly)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/events/{$id}"), eventWriteApiBody(), $viewOnly)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/events/{$id}/hub"), ['cards' => [], 'hubReplacesHome' => false], $viewOnly)->assertForbidden();

    foreach (['announce', 'publish', 'unpublish', 'start', 'undo-start'] as $change) {
        $this->postJson(apiUrl("brands/sxlan/events/{$id}:{$change}"), [], $viewOnly)->assertForbidden();
    }

    foreach (['conclude', 'archive'] as $change) {
        $this->postJson(apiUrl("brands/sxlan/events/{$id}:{$change}"), ['name' => 'wrong'], $viewOnly)->assertForbidden();
    }

    $this->postJson(apiUrl("brands/sxlan/events/{$id}:cancel"), ['name' => 'wrong', 'reasonCode' => 'x'], $viewOnly)->assertForbidden();
    expect(Event::withoutGlobalScopes()->whereKey($id)->sole()->state->value)->toBe('draft');
});

it('finds nothing of another brand and a lifecycle call cannot reach it', function (): void {
    $headers = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $headers);
    $operatorId = Brand::query()->where('slug', 'sxlan')->sole()->operator_id;
    Brand::factory()->create(['operator_id' => $operatorId, 'slug' => 'other']);

    $this->postJson(apiUrl("brands/other/events/{$id}:announce"), [], $headers)->assertNotFound();
    $this->putJson(apiUrl("brands/other/events/{$id}"), eventWriteApiBody(), $headers)->assertNotFound();
    $this->putJson(apiUrl("brands/other/events/{$id}/hub"), ['cards' => [], 'hubReplacesHome' => false], $headers)->assertNotFound();
    $this->postJson(apiUrl("brands/other/events/{$id}:cancel"), ['name' => 'SX31', 'reasonCode' => 'x'], $headers)->assertNotFound();
    $this->postJson(apiUrl('brands/sxlan/events/not-a-key:publish'), [], $headers)->assertNotFound();

    expect(Event::withoutGlobalScopes()->whereKey($id)->sole()->state->value)->toBe('draft');
});

it('walks the lifecycle with a token and names the token in every audit entry', function (): void {
    $headers = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $headers, ['startsAt' => now()->addHours(2)->format('Y-m-d H:i'), 'endsAt' => now()->addDays(2)->format('Y-m-d H:i')]);
    $call = fn (string $change) => $this->postJson(apiUrl("brands/sxlan/events/slug:sx31:{$change}"), [], $headers);

    $call('announce')->assertOk()->assertJsonPath('data.event.state', 'announced')->assertJsonPath('data.warnings', []);
    $call('publish')->assertOk()->assertJsonPath('data.event.state', 'published');
    $call('unpublish')->assertOk()->assertJsonPath('data.event.state', 'announced');
    $call('publish')->assertOk();
    $call('start')->assertOk()->assertJsonPath('data.event.state', 'running')->assertJsonPath('data.warnings', []);
    $call('undo-start')->assertOk()->assertJsonPath('data.event.state', 'published');
    $call('start')->assertOk();

    expect(eventWriteApiAudited($id))->toBe([
        'event.created', 'event.announced', 'event.published', 'event.unpublished', 'event.published',
        'event.started', 'event.start-undone', 'event.started',
    ])
        ->and(DB::table('audit_log_entries')->where('subject_id', $id)->pluck('actor_type')->unique()->all())->toBe(['api_token']);
});

it('refuses a move the lifecycle does not allow with a 422 on state and changes nothing', function (): void {
    $headers = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $headers);

    $this->postJson(apiUrl("brands/sxlan/events/{$id}:start"), [], $headers)->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('state');
    $this->postJson(apiUrl("brands/sxlan/events/{$id}:undo-start"), [], $headers)->assertStatus(422);
    // D-EVT-17: not concluded before its end, even with the right name.
    eventWriteApiMoveTo($id, 'published');
    $this->postJson(apiUrl("brands/sxlan/events/{$id}:conclude"), ['name' => 'SX31'], $headers)->assertStatus(422)->assertJsonValidationErrors('state');

    expect(Event::withoutGlobalScopes()->whereKey($id)->sole()->state->value)->toBe('published');
});

it('warns when Start is more than a day away, and starts anyway (D-EVL-03)', function (): void {
    $headers = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $headers, ['startsAt' => now('Europe/Berlin')->addDays(10)->format('Y-m-d 18:00'), 'endsAt' => now('Europe/Berlin')->addDays(12)->format('Y-m-d 14:00')]);
    eventWriteApiMoveTo($id, 'published');

    $this->postJson(apiUrl("brands/sxlan/events/{$id}:start"), [], $headers)
        ->assertOk()
        ->assertJsonPath('data.event.state', 'running')
        ->assertJsonPath('data.warnings.0.code', 'starts_more_than_a_day_away')
        ->assertJsonPath('data.warnings.0.days', 10)
        ->assertJsonPath('data.warnings.0.message', fn (string $message): bool => str_starts_with($message, 'SX31 starts on ') && str_contains($message, 'in 10 days'));
});

it('concludes only with the event\'s name, compared as the console compares it, and only for a caller who may', function (): void {
    $headers = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $headers, ['name' => 'Ärger Cup', 'slug' => 'aerger']);
    eventWriteApiMoveTo($id, 'running');
    $url = apiUrl("brands/sxlan/events/{$id}:conclude");

    $this->postJson($url, [], $headers)->assertStatus(422)->assertJsonValidationErrors('name');
    $this->postJson($url, ['name' => 'Aerger Cup'], $headers)->assertStatus(422)->assertJsonValidationErrors('name');
    $this->postJson($url, ['name' => 'Ärger  Cup'], $headers)->assertStatus(422)->assertJsonValidationErrors('name');
    $this->postJson($url, ['name' => ''], $headers)->assertStatus(422);
    expect(Event::withoutGlobalScopes()->whereKey($id)->sole()->state->value)->toBe('running');

    // A token that may not conclude is told 403 whatever it sends, not whether the name was right.
    $this->postJson($url, ['name' => 'wrong'], eventWriteApiHeaders(['event.view-events']))->assertForbidden();

    // Case and surrounding whitespace do not count (D-EVL-02, the dialog's rule).
    $this->postJson($url, ['name' => "  ärger cup \n"], $headers)
        ->assertOk()->assertJsonPath('data.event.state', 'concluded')->assertJsonPath('data.event.concludedAt', fn (?string $at): bool => $at !== null);

    $entry = DB::table('audit_log_entries')->where('subject_id', $id)->where('action', 'event.concluded')->sole();
    expect($entry->actor_type)->toBe('api_token');
});

it('cancels with the name and a reason code, then archives with the name', function (): void {
    $headers = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $headers);
    $cancel = apiUrl("brands/sxlan/events/{$id}:cancel");

    $this->postJson($cancel, ['name' => 'SX31'], $headers)->assertStatus(422)->assertJsonValidationErrors('reasonCode');
    $this->postJson($cancel, ['reasonCode' => 'venue-lost'], $headers)->assertStatus(422)->assertJsonValidationErrors('name');
    $this->postJson($cancel, ['name' => 'SX3', 'reasonCode' => 'venue-lost'], $headers)->assertStatus(422)->assertJsonValidationErrors('name');
    expect(Event::withoutGlobalScopes()->whereKey($id)->sole()->state->value)->toBe('draft');

    $this->postJson($cancel, ['name' => 'sx31', 'reasonCode' => 'venue-lost'], $headers)->assertOk()->assertJsonPath('data.event.state', 'cancelled');
    expect(Event::withoutGlobalScopes()->whereKey($id)->sole()->reason_code)->toBe('venue-lost');
    $audit = DB::table('audit_log_entries')->where('subject_id', $id)->where('action', 'event.cancelled')->sole();
    expect($audit->actor_type)->toBe('api_token')->and($audit->context)->toContain('venue-lost');

    $archive = apiUrl("brands/sxlan/events/{$id}:archive");
    $this->postJson($archive, [], $headers)->assertStatus(422)->assertJsonValidationErrors('name');
    $this->postJson($archive, ['name' => 'SX31'], $headers)->assertOk()->assertJsonPath('data.event.state', 'archived');
});

it('dry-runs a lifecycle call and leaves the state and the audit log alone', function (): void {
    $headers = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $headers);
    $before = eventWriteApiAudited($id);

    $this->postJson(apiUrl("brands/sxlan/events/{$id}:publish?dryRun=true"), [], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.event.state', 'published');
    $this->postJson(apiUrl("brands/sxlan/events/{$id}:cancel?dryRun=true"), ['name' => 'SX31', 'reasonCode' => 'x'], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true');
    $this->postJson(apiUrl('brands/sxlan/events?dryRun=true'), eventWriteApiBody(['slug' => 'ghost']), $headers)->assertCreated();

    expect(Event::withoutGlobalScopes()->whereKey($id)->sole()->state->value)->toBe('draft')
        ->and(Event::withoutGlobalScopes()->where('slug', 'ghost')->exists())->toBeFalse()
        ->and(eventWriteApiAudited($id))->toBe($before);
});

it('reads and replaces the live hub layout', function (): void {
    $headers = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $headers);

    $this->getJson(apiUrl("brands/sxlan/events/{$id}/hub"), $headers)->assertOk()->assertExactJson(['data' => ['cards' => [], 'hubReplacesHome' => false]]);
    $this->putJson(apiUrl("brands/sxlan/events/{$id}/hub"), ['cards' => [['key' => 'admission.my-ticket', 'visible' => true], ['key' => 'agenda.programme', 'visible' => false]], 'hubReplacesHome' => true], $headers)
        ->assertOk()->assertJsonPath('data.cards.1.key', 'agenda.programme')->assertJsonPath('data.hubReplacesHome', true);
    $this->getJson(apiUrl("brands/sxlan/events/{$id}/hub"), $headers)->assertJsonPath('data.cards.0.visible', true);
    $this->putJson(apiUrl("brands/sxlan/events/{$id}/hub"), ['cards' => [['key' => 'no key', 'visible' => true]], 'hubReplacesHome' => false], $headers)->assertStatus(422);

    expect(eventWriteApiAudited($id))->toContain('event.hub-layout-saved');
});

it('assigns, unassigns and changes venues, audited with the token', function (): void {
    $headers = eventWriteApiHeaders();
    $id = eventWriteApiCreate($this, $headers);
    $venue = [
        'slug' => 'mensa', 'name' => 'Mensa', 'addressLine1' => 'Zur Schwedenschanze 15', 'addressLine2' => null, 'postalCode' => '18435',
        'city' => 'Stralsund', 'countryCode' => 'DE', 'latitude' => null, 'longitude' => null, 'accessNotes' => null,
    ];
    $venueId = $this->postJson(apiUrl('brands/sxlan/venues'), $venue, $headers)->assertCreated()->json('data.id');

    $this->putJson(apiUrl("brands/sxlan/venues/{$venueId}"), [...$venue, 'name' => 'Mensa Hochschule'], $headers)
        ->assertOk()->assertJsonPath('data.name', 'Mensa Hochschule');
    $this->putJson(apiUrl('brands/sxlan/venues/slug:mensa'), [...$venue, 'city' => 'Rostock'], $headers)->assertOk();
    $this->putJson(apiUrl("brands/sxlan/events/{$id}/venues/{$venueId}"), ['isPrimary' => true], $headers)->assertOk()->assertJsonPath('data.primaryVenue', 'mensa');
    $this->deleteJson(apiUrl("brands/sxlan/events/{$id}/venues/{$venueId}"), [], $headers)->assertOk()->assertJsonPath('data.primaryVenue', null);

    expect(eventWriteApiAudited($id))->toContain('event.venue-assigned', 'event.venue-unassigned')
        ->and(eventWriteApiAudited($venueId))->toBe(['venue.created', 'venue.updated', 'venue.updated'])
        ->and(Venue::withoutGlobalScopes()->whereKey($venueId)->sole()->city)->toBe('Rostock');

    $this->putJson(apiUrl('brands/sxlan/venues/'.$id), [...$venue], eventWriteApiHeaders(['event.view-events']))->assertForbidden();
    $this->deleteJson(apiUrl("brands/sxlan/events/{$id}/venues/{$venueId}"), [], eventWriteApiHeaders(['event.view-events']))->assertForbidden();
});

it('compares a confirming name trimmed and case-insensitively, never empty', function (): void {
    expect(ConfirmedEventName::matches('  sx31 ', 'SX31'))->toBeTrue()
        ->and(ConfirmedEventName::matches("ÄRGER\u{00A0}Cup", 'Ärger'."\u{00A0}".'Cup'))->toBeTrue()
        ->and(ConfirmedEventName::matches('SX 31', 'SX31'))->toBeFalse()
        ->and(ConfirmedEventName::matches('SX31 ', 'SX31 Reloaded'))->toBeFalse()
        ->and(ConfirmedEventName::matches('', ''))->toBeFalse()
        ->and(ConfirmedEventName::matches(' ', ' '))->toBeFalse();
});
