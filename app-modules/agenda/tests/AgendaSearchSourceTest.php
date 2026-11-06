<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\Track;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Models\Event;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Laravel\Pennant\Feature;

/**
 * Programme items in the console search (#677, D-SRC-09): title and speaker,
 * read across events through `BrandAgendaItemsQuery` under `manage-agenda`,
 * and linked to the event's programme editor.
 */

/** Creates the event the way production does, so Agenda's own event summary exists. */
function agendaSearchEvent(Brand $brand, string $name): string
{
    app(BrandContext::class)->set($brand);
    $event = Event::factory()->published()->create(['name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(4))]);

    event(new EventCreated(
        eventId: $event->getKey(),
        brandId: $brand->getKey(),
        slug: $event->slug,
        name: $name,
        startsAt: '2026-11-20 10:00:00',
        endsAt: '2026-11-21 18:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));

    return (string) $event->getKey();
}

/** @param  array<string, mixed>  $attributes */
function agendaSearchItem(Brand $brand, string $eventId, string $title, array $attributes = []): AgendaItem
{
    app(BrandContext::class)->set($brand);

    return AgendaItem::factory()->forEvent($eventId)->create(['title' => $title, ...$attributes]);
}

/** @return array<string, mixed> */
function agendaSearchJson(object $user, string $host, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson("http://{$host}/admin/search/results", searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    return $json;
}

/** @return list<array<string, mixed>> */
function agendaSearchRows(array $answer): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === 'agenda-item') {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function agendaSearchTitles(array $answer): array
{
    return array_column(agendaSearchRows($answer), 'title');
}

/** @return array{0: Brand, 1: Brand, 2: Operator, 3: object} two brands of one operator with Agenda on, and its admin */
function agendaSearchWorld(?array $permissions = null): array
{
    $a = Brand::factory()->create(['slug' => 'agd-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['slug' => 'agd-search-b', 'name' => 'Beta', 'operator_id' => $a->operator_id]);

    foreach ([$a, $b] as $brand) {
        test()->activateModule('agenda', $brand);
    }

    [$operator, $admin] = agendaAdminOperator($a, $permissions);

    return [$a, $b, $operator, $admin];
}

it('finds an item by title or speaker and shows its event, track and speaker', function (): void {
    [$a, , $operator, $admin] = agendaSearchWorld();
    $eventId = agendaSearchEvent($a, 'Summer LAN');
    app(BrandContext::class)->set($a);
    $track = Track::factory()->create(['event_id' => $eventId, 'name' => 'Main stage', 'position' => 1]);
    $talk = agendaSearchItem($a, $eventId, 'Soldering basics', ['speaker' => 'Ada Quill', 'track_id' => $track->getKey()]);

    foreach (['soldering', 'quill'] as $term) {
        expect(agendaSearchTitles(agendaSearchJson($admin, $operator->admin_host, "q={$term}")))->toBe(['Soldering basics']);
    }

    expect(agendaSearchRows(agendaSearchJson($admin, $operator->admin_host, 'q=soldering'))[0])->toMatchArray([
        'id' => $talk->getKey(),
        'type' => 'agenda-item',
        'title' => 'Soldering basics',
        'subtitle' => 'Summer LAN · Main stage · Ada Quill',
        'badge' => 'Draft',
        'url' => "/admin/events/{$eventId}/agenda",
        'personal' => false,
    ])->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('finds a word that is only in the description, with a plain excerpt (D-SRC-05)', function (): void {
    [$a, , $operator, $admin] = agendaSearchWorld();
    $eventId = agendaSearchEvent($a, 'Summer LAN');
    agendaSearchItem($a, $eventId, 'Opening', ['description' => 'Bring a *pineapple* to the stage']);

    $row = agendaSearchRows(agendaSearchJson($admin, $operator->admin_host, 'q=pineapple'))[0];

    expect($row['title'])->toBe('Opening')
        ->and($row['snippet'])->toBe('Bring a pineapple to the stage');
});

it('gives a person without the capability no group and no error', function (): void {
    [$a, , $operator, $admin] = agendaSearchWorld(['platform.access-admin']);
    agendaSearchItem($a, agendaSearchEvent($a, 'Summer LAN'), 'Hidden talk');

    $answer = agendaSearchJson($admin, $operator->admin_host, 'q=hidden');

    expect($answer['groups'])->toBe([])->and($answer['incomplete'])->toBeFalse();
});

it('stays inside the brands in reach and the picked brand, even for an identical title', function (): void {
    [$a, $b, $operator, $admin] = agendaSearchWorld();
    $foreign = Brand::factory()->create(['slug' => 'agd-search-foreign', 'operator_id' => Operator::factory()]);
    $this->activateModule('agenda', $foreign);

    $itemA = agendaSearchItem($a, agendaSearchEvent($a, 'Alpha LAN'), 'Twin talk');
    $itemB = agendaSearchItem($b, agendaSearchEvent($b, 'Beta LAN'), 'Twin talk');
    agendaSearchItem($foreign, agendaSearchEvent($foreign, 'Foreign LAN'), 'Twin talk');

    $all = agendaSearchRows(agendaSearchJson($admin, $operator->admin_host, 'q=twin'));
    expect(array_column($all, 'id'))->toEqualCanonicalizing([$itemA->getKey(), $itemB->getKey()]);

    $picked = agendaSearchRows(agendaSearchJson($admin, $operator->admin_host, 'q=twin&scope=brand', [ConsoleSelection::SESSION_BRAND => $b->getKey()]));
    expect(array_column($picked, 'id'))->toBe([$itemB->getKey()]);
});

it('skips a brand that has Agenda switched off', function (): void {
    [$a, $b, $operator, $admin] = agendaSearchWorld();
    $itemA = agendaSearchItem($a, agendaSearchEvent($a, 'Alpha LAN'), 'Gated talk');
    agendaSearchItem($b, agendaSearchEvent($b, 'Beta LAN'), 'Gated talk');
    Feature::for($b)->deactivate(app(ModuleGate::class)->featureName('agenda'));

    expect(array_column(agendaSearchRows(agendaSearchJson($admin, $operator->admin_host, 'q=gated')), 'id'))->toBe([$itemA->getKey()]);
});

it('narrows to the picked event', function (): void {
    [$a, , $operator, $admin] = agendaSearchWorld();
    $first = agendaSearchEvent($a, 'First LAN');
    $second = agendaSearchEvent($a, 'Second LAN');
    agendaSearchItem($a, $first, 'Talk one');
    agendaSearchItem($a, $second, 'Talk two');

    $answer = agendaSearchJson($admin, $operator->admin_host, 'q=talk&scope=event', [
        ConsoleSelection::SESSION_BRAND => $a->getKey(),
        ConsoleSelection::SESSION_EVENT => $second,
    ]);

    expect(agendaSearchTitles($answer))->toBe(['Talk two']);
});

it('treats % and _ in the term as themselves', function (): void {
    [$a, , $operator, $admin] = agendaSearchWorld();
    $eventId = agendaSearchEvent($a, 'Summer LAN');
    agendaSearchItem($a, $eventId, '100% talk');
    agendaSearchItem($a, $eventId, '100 talk');
    agendaSearchItem($a, $eventId, 'Snake_talk');
    agendaSearchItem($a, $eventId, 'Snakextalk');

    expect(agendaSearchTitles(agendaSearchJson($admin, $operator->admin_host, 'q='.urlencode('0%'))))->toBe(['100% talk'])
        ->and(agendaSearchTitles(agendaSearchJson($admin, $operator->admin_host, 'q='.urlencode('e_t'))))->toBe(['Snake_talk']);
});

it('links to the event\'s programme editor, which the person can open', function (): void {
    [$a, , $operator, $admin] = agendaSearchWorld();
    agendaSearchItem($a, agendaSearchEvent($a, 'Summer LAN'), 'Open talk');

    $url = agendaSearchRows(agendaSearchJson($admin, $operator->admin_host, 'q=open'))[0]['url'];

    $this->actingAs($admin)->get("http://{$operator->admin_host}{$url}")->assertOk();
});

it('answers with the same number of queries for one hit and for many', function (): void {
    [$a, , $operator, $admin] = agendaSearchWorld();
    $eventId = agendaSearchEvent($a, 'Summer LAN');
    app(BrandContext::class)->set($a);
    agendaSearchItem($a, $eventId, 'Budget talk 0', ['track_id' => Track::factory()->create(['event_id' => $eventId, 'name' => 'Track 0', 'position' => 1])->getKey()]);

    $count = function () use ($admin, $operator): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        agendaSearchJson($admin, $operator->admin_host, 'q=budget');

        return $queries;
    };

    $count();
    $few = $count();

    foreach (range(1, 5) as $n) {
        app(BrandContext::class)->set($a);
        agendaSearchItem($a, agendaSearchEvent($a, "Budget LAN {$n}"), "Budget talk {$n}", ['track_id' => Track::factory()->create(['event_id' => $eventId, 'name' => "Track {$n}", 'position' => $n + 1])->getKey()]);
    }

    expect(agendaSearchRows(agendaSearchJson($admin, $operator->admin_host, 'q=budget')))->toHaveCount(6)
        ->and($count())->toBe($few);
});
