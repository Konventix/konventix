<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Agenda\Actions\CancelAgendaItem;
use Konventix\Agenda\Actions\DeleteAgendaItem;
use Konventix\Agenda\Actions\PublishAgendaItem;
use Konventix\Agenda\Actions\SaveAgendaItem;
use Konventix\Agenda\Actions\SaveCompetitionSelection;
use Konventix\Agenda\Actions\SaveLocations;
use Konventix\Agenda\Actions\SaveTracks;
use Konventix\Agenda\Data\AgendaItemData;
use Konventix\Agenda\Data\CompetitionEntryData;
use Konventix\Agenda\Data\LocationData;
use Konventix\Agenda\Data\TrackData;
use Konventix\Agenda\Enums\ItemState;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\Location;
use Konventix\Agenda\Models\Track;
use Konventix\Agenda\Queries\EventSummariesQuery;
use Konventix\Agenda\Queries\ProgrammeEventsQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for Agenda (spec Part D): one denial test per Action — refused
 * without the capability, audited, nothing written — then the row half and
 * the Queries. The console behaviour itself stays pinned by AgendaAdminTest,
 * CompetitionSelectionTest and ProgrammePageTest.
 */
it('refuses CancelAgendaItem without ManageAgenda, audited', function (): void {
    $this->withBrand();
    $item = AgendaItem::factory()->forEvent((string) Str::ulid())->published()->create();

    agendaAssertDenied(CancelAgendaItem::class, $item, 'Referent krank');

    expect($item->fresh()->state)->toBe(ItemState::Published);
});

it('refuses PublishAgendaItem without ManageAgenda, audited', function (): void {
    $this->withBrand();
    $item = AgendaItem::factory()->forEvent((string) Str::ulid())->create();

    agendaAssertDenied(PublishAgendaItem::class, $item);

    expect($item->fresh()->state)->toBe(ItemState::Draft);
});

it('refuses DeleteAgendaItem without ManageAgenda, audited', function (): void {
    $this->withBrand();
    $item = AgendaItem::factory()->forEvent((string) Str::ulid())->create();

    agendaAssertDenied(DeleteAgendaItem::class, $item);

    expect(AgendaItem::query()->whereKey($item->id)->exists())->toBeTrue();
});

it('refuses SaveAgendaItem without ManageAgenda, audited', function (): void {
    $brand = $this->withBrand();

    agendaAssertDenied(SaveAgendaItem::class, (string) Str::ulid(), $brand->id, agendaItemData());

    expect(AgendaItem::query()->count())->toBe(0);
});

it('refuses SaveTracks without ManageAgenda, audited', function (): void {
    $brand = $this->withBrand();

    agendaAssertDenied(SaveTracks::class, (string) Str::ulid(), $brand->id, [
        TrackData::from(['id' => null, 'name' => 'Bühne', 'position' => 1]),
    ]);

    expect(Track::query()->count())->toBe(0);
});

it('refuses SaveLocations without ManageAgenda, audited', function (): void {
    $brand = $this->withBrand();

    agendaAssertDenied(SaveLocations::class, (string) Str::ulid(), $brand->id, [
        LocationData::from(['id' => null, 'name' => 'Halle 3', 'venueId' => null, 'position' => 1]),
    ]);

    expect(Location::query()->count())->toBe(0);
});

it('refuses SaveCompetitionSelection without ManageAgenda, audited', function (): void {
    $brand = $this->withBrand();

    agendaAssertDenied(SaveCompetitionSelection::class, (string) Str::ulid(), $brand->id, [
        CompetitionEntryData::from(['competitionId' => (string) Str::ulid(), 'trackId' => null, 'position' => 0]),
    ]);
});

it('lets a person with the capability act only inside a resolved console scope of a brand that runs Agenda', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('agenda', $brand);
    $eventId = (string) Str::ulid();
    [$operator, $admin] = agendaAdminOperator($brand);

    // The operator's team is the one the console middleware would set.
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());

    $tracks = [TrackData::from(['id' => null, 'name' => 'Bühne', 'position' => 1])];

    // The capability is held, but no console request resolved a scope: the
    // row rule refuses, the denial is audited, nothing is written.
    expect(fn () => app(ActionDispatcher::class)->dispatch(SaveTracks::class, $eventId, $brand->id, $tracks))
        ->toThrow(AuthorizationDenied::class);
    expect(Track::query()->count())->toBe(0);

    app(ConsoleScope::class)->resolve($operator, $admin);

    app(ActionDispatcher::class)->dispatch(SaveTracks::class, $eventId, $brand->id, $tracks);

    expect(Track::query()->where('event_id', $eventId)->count())->toBe(1);
});

/**
 * The row half with the capability held and the console scope resolved: the
 * brand's own module switch (ADR-0003) is what refuses, and an item of a
 * brand the person does not administer is never theirs to touch.
 */
it('refuses Cancel, Publish and Delete on an item of a brand with Agenda off, even with the capability held', function (): void {
    $brand = $this->withBrand();
    $item = AgendaItem::factory()->forEvent((string) Str::ulid())->published()->create();
    [$operator, $admin] = agendaAdminOperator($brand);

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);

    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(CancelAgendaItem::class, $item, 'Referent krank'))->toThrow(AuthorizationDenied::class);
    expect(fn () => $dispatcher->dispatch(PublishAgendaItem::class, $item))->toThrow(AuthorizationDenied::class);
    expect(fn () => $dispatcher->dispatch(DeleteAgendaItem::class, $item))->toThrow(AuthorizationDenied::class);

    expect($item->fresh()->state)->toBe(ItemState::Published)
        ->and(AgendaItem::query()->whereKey($item->id)->exists())->toBeTrue();

    // Switched on, the same person may act: the refusal above was the switch.
    $this->activateModule('agenda', $brand);

    $dispatcher->dispatch(CancelAgendaItem::class, $item, 'Referent krank');

    expect($item->fresh()->state)->toBe(ItemState::Cancelled);
});

it('refuses SaveAgendaItem on an item of another brand even when the posted brand is the person\'s own', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('agenda', $brand);
    [$operator, $admin] = agendaAdminOperator($brand);

    // A sibling brand of the same operator that does not run Agenda: the
    // dispatcher's console-scope guard lets it through, so the row rule is
    // what refuses it (a brand of another operator never gets that far: the
    // dispatcher answers it with a 404 first).
    $other = $this->withBrand(Brand::factory()->create());
    $foreign = AgendaItem::factory()->forEvent((string) Str::ulid())->create(['title' => 'Theirs']);
    $this->withBrand($brand);

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);

    expect(fn () => app(ActionDispatcher::class)->dispatch(SaveAgendaItem::class, (string) Str::ulid(), $brand->id, agendaItemData(['title' => 'Hijacked']), $foreign))
        ->toThrow(AuthorizationDenied::class);

    expect($foreign->fresh()->title)->toBe('Theirs');
});

it('lets a system actor through the row rule', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    app(ActionDispatcher::class)->as(Actor::system('agenda:test'))->dispatch(SaveTracks::class, $eventId, $brand->id, [
        TrackData::from(['id' => null, 'name' => 'Bühne', 'position' => 1]),
    ]);

    expect(Track::query()->where('event_id', $eventId)->count())->toBe(1);
});

it('asks the console Queries for the capability and narrows them to the given brands', function (): void {
    $brand = $this->withBrand();
    $event = agendaPublishedEvent($brand);
    $this->actingAs(User::factory()->create());

    expect(fn () => app(ActionDispatcher::class)->query(EventSummariesQuery::class, [$brand->id]))
        ->toThrow(AuthorizationDenied::class);

    $system = app(ActionDispatcher::class)->as(Actor::system('agenda:test'));

    expect($system->query(EventSummariesQuery::class, [])->count())->toBe(0)
        ->and($system->query(EventSummariesQuery::class, [$brand->id])->where('event_id', $event->getKey())->count())->toBe(1);
});

it('reads the programme Query as a visitor under the named public actor and as a signed-in person', function (): void {
    $brand = $this->withBrand();
    $event = agendaPublishedEvent($brand);

    $visitor = app(ActionDispatcher::class)->as(Actor::system('agenda:public'));

    expect($visitor->query(ProgrammeEventsQuery::class)->where('slug', 'agenda-testcon')->exists())->toBeTrue();

    $this->actingAs(User::factory()->create());

    expect(app(ActionDispatcher::class)->query(ProgrammeEventsQuery::class)->where('event_id', $event->getKey())->exists())->toBeTrue();
});

it('keeps a draft event out of the programme Query for a visitor and a person alike', function (): void {
    $brand = $this->withBrand();
    $draft = agendaPublishedEvent($brand, publish: false);

    $visitor = app(ActionDispatcher::class)->as(Actor::system('agenda:public'));

    expect($visitor->query(ProgrammeEventsQuery::class)->where('event_id', $draft->getKey())->exists())->toBeFalse();

    $this->actingAs(User::factory()->create());

    expect(app(ActionDispatcher::class)->query(ProgrammeEventsQuery::class)->where('event_id', $draft->getKey())->exists())->toBeFalse();
});

it('refuses SaveAgendaItem for a track, location or event that is not the posted brand\'s own', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('agenda', $brand);
    $event = agendaPublishedEvent($brand);
    $eventId = (string) $event->getKey();
    [$operator, $admin] = agendaAdminOperator($brand);

    $ownTrack = Track::factory()->forEvent($eventId)->create();
    $foreignTrack = Track::factory()->forEvent((string) Str::ulid())->create();
    $foreignLocation = Location::factory()->forEvent((string) Str::ulid())->create();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);
    $dispatch = fn (string $event, AgendaItemData $data) => app(ActionDispatcher::class)
        ->dispatch(SaveAgendaItem::class, $event, $brand->id, $data);

    expect(fn () => $dispatch($eventId, agendaItemData(['trackId' => $foreignTrack->id])))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatch($eventId, agendaItemData(['locationId' => $foreignLocation->id])))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatch((string) Str::ulid(), agendaItemData()))->toThrow(AuthorizationDenied::class);

    expect($dispatch($eventId, agendaItemData(['trackId' => $ownTrack->id]))->track_id)->toBe($ownTrack->id);
});
