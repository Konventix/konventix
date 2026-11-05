<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Agenda\Actions\PublishAgendaItem;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\CompetitionEntry;
use Konventix\Agenda\Models\Location;
use Konventix\Agenda\Models\Track;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The programme editor through the token API (#662): the console's writes over
 * the same Actions, so the answers are the console's (ADR-0073, ADR-0015).
 * Helper names are prefixed `agendaApi`.
 */
it('reads the tracks, places, items with their state and the selectable competitions', function (): void {
    ['secret' => $secret, 'event' => $event, 'brand' => $brand] = agendaApiWorld();
    $track = Track::factory()->forEvent($event->getKey())->create(['name' => 'Main stage', 'position' => 0]);
    $place = Location::factory()->forEvent($event->getKey())->create(['name' => 'Hall 3', 'position' => 0]);
    $draft = AgendaItem::factory()->forEvent($event->getKey())->create(['title' => 'Soldering']);
    $off = AgendaItem::factory()->forEvent($event->getKey())->cancelled('Speaker ill')->create(['title' => 'Keynote']);
    $competition = agendaPublishedCompetition($brand, $event->getKey());
    $headers = apiHeaders($secret);

    $this->getJson(agendaApiPath($event, 'tracks'), $headers)->assertOk()
        ->assertJsonPath('data.0.id', $track->id)->assertJsonPath('data.0.name', 'Main stage');
    $this->getJson(agendaApiPath($event, 'places'), $headers)->assertOk()
        ->assertJsonPath('data.0.id', $place->id)->assertJsonPath('data.0.venueId', null);
    $this->getJson(agendaApiPath($event, 'competition-selection'), $headers)->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.competitionId', $competition)->assertJsonPath('data.0.selected', false);

    $items = $this->getJson(agendaApiPath($event, 'items'), $headers)->assertOk()->assertJsonPath('meta.count', 2)->json('data');
    $byTitle = collect($items)->keyBy('title');
    expect($byTitle['Soldering']['state'])->toBe('draft')->and($byTitle['Soldering']['id'])->toBe($draft->id)
        ->and($byTitle['Keynote']['state'])->toBe('cancelled')->and($byTitle['Keynote']['cancelledReason'])->toBe('Speaker ill')->and($byTitle['Keynote']['id'])->toBe($off->id);

    $this->getJson(agendaApiPath($event, 'items').'?state=cancelled', $headers)->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.title', 'Keynote');
});

it('replaces the whole set of tracks, keeping the items of a removed track untracked, and audits the token', function (): void {
    ['secret' => $secret, 'event' => $event] = agendaApiWorld();
    $keep = Track::factory()->forEvent($event->getKey())->create(['name' => 'Old name', 'position' => 0]);
    $gone = Track::factory()->forEvent($event->getKey())->create(['name' => 'Gone', 'position' => 1]);
    $item = AgendaItem::factory()->forEvent($event->getKey())->create(['track_id' => $gone->id]);

    $answer = $this->putJson(agendaApiPath($event, 'tracks'), ['tracks' => [
        ['id' => $keep->id, 'name' => 'Renamed', 'position' => 1],
        ['name' => 'Workshops', 'position' => 0],
    ]], apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data');

    expect($answer->json('data.0.name'))->toBe('Workshops')
        ->and($answer->json('data.1.id'))->toBe($keep->id)->and($answer->json('data.1.name'))->toBe('Renamed')
        ->and(Track::withoutBrandScope()->whereKey($gone->id)->exists())->toBeFalse()
        ->and($item->fresh()->track_id)->toBeNull()
        ->and(agendaApiAudited())->toBe(['agenda.tracks-saved']);

    $entry = DB::table('audit_log_entries')->where('action', 'agenda.tracks-saved')->sole();
    expect($entry->actor_type)->toBe('api_token')->and($entry->subject_id)->toBe($event->getKey());
});

it('refuses a set with two tracks of one name, as a validation error on the row, and writes nothing', function (): void {
    ['secret' => $secret, 'event' => $event] = agendaApiWorld();
    Track::factory()->forEvent($event->getKey())->create(['name' => 'Kept']);

    $this->putJson(agendaApiPath($event, 'tracks'), ['tracks' => [['name' => 'A', 'position' => 0], ['name' => 'a', 'position' => 1]]], apiHeaders($secret))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['tracks.0.name', 'tracks.1.name']);
    $this->putJson(agendaApiPath($event, 'tracks'), [], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors('tracks');

    expect(Track::withoutBrandScope()->pluck('name')->all())->toBe(['Kept']);
});

it('replaces the places and the competition selection as whole sets, and refuses a competition of another event', function (): void {
    ['secret' => $secret, 'event' => $event, 'brand' => $brand] = agendaApiWorld();
    $headers = apiHeaders($secret);
    $old = Location::factory()->forEvent($event->getKey())->create(['name' => 'Old hall']);
    $first = agendaPublishedCompetition($brand, $event->getKey());
    $second = agendaPublishedCompetition($brand, $event->getKey(), ['name' => 'Chess', 'slug' => 'chess']);

    $this->putJson(agendaApiPath($event, 'places'), ['places' => [['name' => 'Hall 1', 'position' => 0]]], $headers)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Hall 1');
    expect(Location::withoutBrandScope()->whereKey($old->id)->exists())->toBeFalse();

    $this->putJson(agendaApiPath($event, 'competition-selection'), ['competitions' => [['competitionId' => $first, 'position' => 0]]], $headers)
        ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.competitionId', $first)->assertJsonPath('data.0.selected', true)->assertJsonPath('data.1.selected', false);
    $this->putJson(agendaApiPath($event, 'competition-selection'), ['competitions' => [['competitionId' => $second, 'position' => 0]]], $headers)->assertOk();
    expect(CompetitionEntry::withoutBrandScope()->pluck('competition_id')->all())->toBe([$second]);

    $this->putJson(agendaApiPath($event, 'competition-selection'), ['competitions' => [['competitionId' => (string) Str::ulid(), 'position' => 0]]], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('competitions.0.competitionId');
    expect(CompetitionEntry::withoutBrandScope()->pluck('competition_id')->all())->toBe([$second])
        ->and(agendaApiAudited())->toBe(['agenda.places-saved', 'agenda.competition-selection-saved', 'agenda.competition-selection-saved']);
});

it('creates a draft item, changes it, publishes it, calls it off and deletes another, each audited', function (): void {
    ['secret' => $secret, 'event' => $event] = agendaApiWorld();
    $headers = apiHeaders($secret);
    $track = Track::factory()->forEvent($event->getKey())->create();

    $created = $this->postJson(agendaApiPath($event, 'items'), [
        'title' => 'Soldering', 'trackId' => $track->id, 'startsAt' => '2026-11-20T15:00:00+01:00', 'endsAt' => '2026-11-20T16:30:00+01:00', 'speaker' => 'Mia',
    ], $headers)->assertCreated()->assertJsonPath('data.state', 'draft')->assertJsonPath('data.trackId', $track->id);
    $id = $created->json('data.id');
    // The stored instant is UTC, and the answer says the same moment.
    expect(AgendaItem::withoutBrandScope()->findOrFail($id)->starts_at->toIso8601String())->toBe('2026-11-20T14:00:00+00:00');

    $this->putJson(agendaApiPath($event, "items/{$id}"), ['title' => 'Soldering II', 'startsAt' => '2026-11-20T15:00:00+01:00'], $headers)
        ->assertOk()->assertJsonPath('data.title', 'Soldering II')->assertJsonPath('data.trackId', null)->assertJsonPath('data.speaker', null);

    $this->postJson(agendaApiPath($event, "items/{$id}/publish"), [], $headers)->assertOk()->assertJsonPath('data.state', 'published');
    // Publishing again changes nothing and records nothing.
    $this->postJson(agendaApiPath($event, "items/{$id}/publish"), [], $headers)->assertOk()->assertJsonPath('data.state', 'published');
    $this->postJson(agendaApiPath($event, "items/{$id}/cancel"), ['reason' => 'Speaker ill'], $headers)
        ->assertOk()->assertJsonPath('data.state', 'cancelled')->assertJsonPath('data.cancelledReason', 'Speaker ill');

    $other = AgendaItem::factory()->forEvent($event->getKey())->create();
    $this->deleteJson(agendaApiPath($event, "items/{$other->id}"), [], $headers)->assertNoContent();

    expect(AgendaItem::withoutBrandScope()->whereKey($other->id)->exists())->toBeFalse()
        ->and(agendaApiAudited())->toBe(['agenda.item-created', 'agenda.item-updated', 'agenda.item-published', 'agenda.item-cancelled', 'agenda.item-deleted']);

    $entry = DB::table('audit_log_entries')->where('action', 'agenda.item-published')->sole();
    expect($entry->subject_id)->toBe($id)->and($entry->actor_type)->toBe('api_token');
});

it('validates an item like the console does', function (): void {
    ['secret' => $secret, 'event' => $event] = agendaApiWorld();
    $headers = apiHeaders($secret);

    $this->postJson(agendaApiPath($event, 'items'), ['description' => 'no title or time'], $headers)
        ->assertStatus(422)->assertJsonValidationErrors(['title', 'startsAt', 'endsAt']);
    $this->postJson(agendaApiPath($event, 'items'), ['title' => 'Quiz', 'startsAt' => '2026-11-20T15:00:00+01:00', 'competitionPause' => 'stop'], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('competitionPause');
    // A `state` in the body is not a way to publish.
    $this->postJson(agendaApiPath($event, 'items'), ['title' => 'Quiz', 'startsAt' => '2026-11-20T15:00:00+01:00', 'state' => 'published'], $headers)
        ->assertCreated()->assertJsonPath('data.state', 'draft');

    expect(AgendaItem::withoutBrandScope()->count())->toBe(1);
});

it('refuses to delete a published item and keeps it', function (): void {
    ['secret' => $secret, 'event' => $event] = agendaApiWorld();
    $item = agendaPublishedItem($event->getKey(), 'Keynote', '2026-11-20T15:00:00+01:00');

    $this->deleteJson(agendaApiPath($event, "items/{$item->id}"), [], apiHeaders($secret))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('item');

    expect(AgendaItem::withoutBrandScope()->whereKey($item->id)->exists())->toBeTrue()->and(agendaApiAudited())->toBe([]);
});

it('does not create a second item when a create is retried with the same key', function (): void {
    ['secret' => $secret, 'event' => $event] = agendaApiWorld();
    $headers = [...apiHeaders($secret), 'Idempotency-Key' => 'retry-1'];
    $body = ['title' => 'Soldering', 'startsAt' => '2026-11-20T15:00:00+01:00'];

    $first = $this->postJson(agendaApiPath($event, 'items'), $body, $headers)->assertCreated();
    $second = $this->postJson(agendaApiPath($event, 'items'), $body, $headers)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect($second->json('data.id'))->toBe($first->json('data.id'))->and(AgendaItem::withoutBrandScope()->count())->toBe(1);
});

it('refuses every read and write without manage-agenda, and writes nothing', function (): void {
    ['secret' => $secret, 'event' => $event] = agendaApiWorld(['platform.view-brands']);
    $item = AgendaItem::factory()->forEvent($event->getKey())->create();
    $headers = apiHeaders($secret);
    $before = agendaApiSnapshot();

    foreach (['tracks', 'places', 'competition-selection', 'items'] as $read) {
        $this->getJson(agendaApiPath($event, $read), $headers)->assertForbidden()->assertJsonPath('code', 'forbidden');
    }

    $this->putJson(agendaApiPath($event, 'tracks'), ['tracks' => [['name' => 'X', 'position' => 0]]], $headers)->assertForbidden();
    $this->putJson(agendaApiPath($event, 'places'), ['places' => [['name' => 'X', 'position' => 0]]], $headers)->assertForbidden();
    $this->putJson(agendaApiPath($event, 'competition-selection'), ['competitions' => []], $headers)->assertForbidden();
    $this->postJson(agendaApiPath($event, 'items'), ['title' => 'X', 'startsAt' => '2026-11-20T15:00:00+01:00'], $headers)->assertForbidden();
    $this->putJson(agendaApiPath($event, "items/{$item->id}"), ['title' => 'X', 'startsAt' => '2026-11-20T15:00:00+01:00'], $headers)->assertForbidden();
    $this->postJson(agendaApiPath($event, "items/{$item->id}/publish"), [], $headers)->assertForbidden();
    $this->postJson(agendaApiPath($event, "items/{$item->id}/cancel"), [], $headers)->assertForbidden();
    $this->deleteJson(agendaApiPath($event, "items/{$item->id}"), [], $headers)->assertForbidden();

    expect(agendaApiSnapshot())->toBe($before);
});

it('reads and writes nothing for a brand with Agenda switched off', function (): void {
    ['secret' => $secret, 'event' => $event, 'brand' => $brand] = agendaApiWorld();
    $item = AgendaItem::factory()->forEvent($event->getKey())->create();
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('agenda'));
    $headers = apiHeaders($secret);
    $before = agendaApiSnapshot();

    foreach (['tracks', 'places', 'competition-selection', 'items'] as $read) {
        $this->getJson(agendaApiPath($event, $read), $headers)->assertForbidden();
    }

    $this->putJson(agendaApiPath($event, 'tracks'), ['tracks' => []], $headers)->assertForbidden();
    $this->putJson(agendaApiPath($event, 'places'), ['places' => []], $headers)->assertForbidden();
    $this->putJson(agendaApiPath($event, 'competition-selection'), ['competitions' => []], $headers)->assertForbidden();
    $this->postJson(agendaApiPath($event, 'items'), ['title' => 'X', 'startsAt' => '2026-11-20T15:00:00+01:00'], $headers)->assertForbidden();
    $this->putJson(agendaApiPath($event, "items/{$item->id}"), ['title' => 'X', 'startsAt' => '2026-11-20T15:00:00+01:00'], $headers)->assertForbidden();
    $this->postJson(agendaApiPath($event, "items/{$item->id}/publish"), [], $headers)->assertForbidden();
    $this->postJson(agendaApiPath($event, "items/{$item->id}/cancel"), [], $headers)->assertForbidden();
    $this->deleteJson(agendaApiPath($event, "items/{$item->id}"), [], $headers)->assertForbidden();

    expect(agendaApiSnapshot())->toBe($before);
});

it('answers 404 for an event or item of another brand or event, and touches nothing', function (): void {
    ['secret' => $secret, 'event' => $event, 'brand' => $brand] = agendaApiWorld();
    $headers = apiHeaders($secret);
    $mine = AgendaItem::factory()->forEvent($event->getKey())->create(['title' => 'Mine']);

    // Another brand of the same operator, with its own event and item.
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('agenda', $other);
    $foreignEvent = agendaPublishedEvent($other);
    $foreign = AgendaItem::factory()->forEvent($foreignEvent->getKey())->create(['title' => 'Theirs']);
    app(BrandContext::class)->set($brand);
    $before = agendaApiSnapshot();

    // The foreign event under my brand, and the foreign item under my event.
    foreach (['tracks', 'places', 'competition-selection', 'items'] as $read) {
        $this->getJson(agendaApiPath($foreignEvent, $read), $headers)->assertNotFound();
    }

    $this->putJson(agendaApiPath($foreignEvent, 'tracks'), ['tracks' => []], $headers)->assertNotFound();
    $this->postJson(agendaApiPath($foreignEvent, 'items'), ['title' => 'X', 'startsAt' => '2026-11-20T15:00:00+01:00'], $headers)->assertNotFound();
    $this->putJson(agendaApiPath($event, "items/{$foreign->id}"), ['title' => 'X', 'startsAt' => '2026-11-20T15:00:00+01:00'], $headers)->assertNotFound();
    $this->postJson(agendaApiPath($event, "items/{$foreign->id}/publish"), [], $headers)->assertNotFound();
    $this->postJson(agendaApiPath($event, "items/{$foreign->id}/cancel"), [], $headers)->assertNotFound();
    $this->deleteJson(agendaApiPath($event, "items/{$foreign->id}"), [], $headers)->assertNotFound();
    // Their own path works for the token (same operator).
    $this->getJson(agendaApiPath($foreignEvent, 'items', 'other'), $headers)->assertOk()->assertJsonPath('data.0.id', $foreign->id);

    expect(agendaApiSnapshot())->toBe($before)->and($mine->fresh()->title)->toBe('Mine');
});

it('leaves everything as it was on a dry run of each write, and sends and records nothing', function (): void {
    ['secret' => $secret, 'event' => $event, 'brand' => $brand] = agendaApiWorld();
    $headers = apiHeaders($secret);
    $track = Track::factory()->forEvent($event->getKey())->create(['name' => 'Main']);
    Location::factory()->forEvent($event->getKey())->create(['name' => 'Hall']);
    $competition = agendaPublishedCompetition($brand, $event->getKey());
    $draft = AgendaItem::factory()->forEvent($event->getKey())->create(['title' => 'Draft', 'starts_at' => '2026-11-20 15:00:00', 'ends_at' => '2026-11-20 16:00:00']);
    $live = agendaPublishedItem($event->getKey(), 'Quiz', '2026-11-20T18:00:00+00:00', '2026-11-20T19:00:00+00:00');
    $live->forceFill(['competition_pause' => 'stop'])->save();
    app(PublishAgendaItem::class)->handle($live->refresh()->forceFill(['state' => 'draft']));
    expect(CompetitionPause::withoutBrandScope()->count())->toBe(1);

    $before = agendaApiSnapshot();
    $time = ['startsAt' => '2026-11-20T15:00:00+01:00', 'endsAt' => '2026-11-20T16:00:00+01:00'];

    $writes = [
        ['put', 'tracks', ['tracks' => []]],
        ['put', 'places', ['places' => [['name' => 'New hall', 'position' => 0]]]],
        ['put', 'competition-selection', ['competitions' => [['competitionId' => $competition, 'trackId' => $track->id, 'position' => 0]]]],
        ['post', 'items', ['title' => 'New', ...$time]],
        ['put', "items/{$draft->id}", ['title' => 'Changed', ...$time]],
        // A reschedule of a published, flagged item: Competition would move its pause.
        ['put', "items/{$live->id}", ['title' => 'Quiz', 'startsAt' => '2026-11-20T20:00:00+00:00', 'endsAt' => '2026-11-20T21:00:00+00:00', 'competitionPause' => 'stop']],
        ['post', "items/{$draft->id}/publish", []],
        ['post', "items/{$live->id}/cancel", ['reason' => 'Rain']],
        ['delete', "items/{$draft->id}", []],
    ];

    foreach ($writes as [$method, $path, $body]) {
        $this->json($method, agendaApiPath($event, $path).'?dryRun=true', $body, $headers)
            ->assertSuccessful()->assertHeader('Konventix-Dry-Run', 'true');

        expect(agendaApiSnapshot())->toBe($before, "{$method} {$path}");
    }
});

it('projects the pause and counts the item once the publish has committed, and not on a dry run', function (): void {
    ['secret' => $secret, 'event' => $event] = agendaApiWorld();
    $headers = apiHeaders($secret);
    $id = $this->postJson(agendaApiPath($event, 'items'), [
        'title' => 'Night quiz', 'startsAt' => '2026-11-20T19:00:00+00:00', 'endsAt' => '2026-11-20T20:00:00+00:00', 'competitionPause' => 'stop',
    ], $headers)->assertCreated()->json('data.id');

    $this->postJson(agendaApiPath($event, "items/{$id}/publish").'?dryRun=true', [], $headers)->assertOk();
    expect(CompetitionPause::withoutBrandScope()->count())->toBe(0);

    $this->postJson(agendaApiPath($event, "items/{$id}/publish"), [], $headers)->assertOk();
    expect(CompetitionPause::withoutBrandScope()->where('agenda_item_id', $id)->sole()->label)->toBe('Night quiz');

    $this->postJson(agendaApiPath($event, "items/{$id}/cancel"), ['reason' => 'Rain'], $headers)->assertOk();
    expect(CompetitionPause::withoutBrandScope()->count())->toBe(0);
});

it('delivers the item events at the commit of a surrounding transaction and drops them on its rollback', function (): void {
    ['event' => $event] = agendaApiWorld();
    $item = AgendaItem::factory()->forEvent($event->getKey())->create(['title' => 'Quiz', 'starts_at' => '2026-11-20 18:00:00', 'ends_at' => '2026-11-20 19:00:00', 'competition_pause' => 'stop']);

    // The console never wraps these Actions; a seeder or a dry run does. Competition's projection follows the commit, never a rolled-back write.
    DB::beginTransaction();
    app(PublishAgendaItem::class)->handle($item);
    expect(CompetitionPause::withoutBrandScope()->count())->toBe(0);
    DB::rollBack();
    expect(CompetitionPause::withoutBrandScope()->count())->toBe(0);

    DB::transaction(fn () => app(PublishAgendaItem::class)->handle($item->fresh()));
    expect(CompetitionPause::withoutBrandScope()->count())->toBe(1);
});
