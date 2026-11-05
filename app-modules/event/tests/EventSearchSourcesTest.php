<?php

declare(strict_types=1);

use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Events and venues in the console search (#677): read through the lists'
 * own Queries, so the person finds what the list would show them, in the
 * brands they reach, and nowhere a link would lead to a closed door.
 */
function eventSearchSetup(array $permissions = ['platform.access-admin', 'event.view-events', 'event.view-venues']): array
{
    [$operator, $admin] = eventsAdminOperator($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'ev-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'ev-search-b', 'name' => 'Beta']);

    return [$operator, $admin, $a, $b];
}

function eventSearchIn(Brand $brand, string $name, array $attributes = []): Event
{
    app(BrandContext::class)->set($brand);

    return Event::factory()->create(['name' => $name, ...$attributes]);
}

/** @return array<string, mixed> */
function eventSearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson('http://admin.eventsadmin.test/admin/search/results', searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    return $json;
}

/** @return list<string> */
function eventSearchTitles(array $answer, string $type): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === $type) {
            return array_column($group['results'], 'title');
        }
    }

    return [];
}

it('finds events by name and slug as the events list does, with the list\'s state', function (): void {
    [, $admin, $a] = eventSearchSetup();
    $event = eventSearchIn($a, 'Spring Gathering', ['slug' => 'spring-gathering']);

    $byName = eventSearchJson($admin, 'q=gathering');
    $bySlug = eventSearchJson($admin, 'q=spring-gath');

    expect(eventSearchTitles($byName, 'event'))->toBe(['Spring Gathering'])
        ->and(eventSearchTitles($bySlug, 'event'))->toBe(['Spring Gathering'])
        ->and($byName['groups'][0]['label'])->toBe('Events')
        ->and($byName['groups'][0]['results'][0])->toMatchArray([
            'id' => $event->getKey(),
            'url' => '/admin/events/'.$event->getKey(),
            'subtitle' => 'spring-gathering · Alpha',
            'personal' => false,
        ]);
});

it('treats % and _ in the term as themselves', function (): void {
    [, $admin, $a] = eventSearchSetup();
    eventSearchIn($a, '100% Party', ['slug' => 'party-one']);
    eventSearchIn($a, '100 Party', ['slug' => 'party-two']);
    eventSearchIn($a, 'Snake_case Night', ['slug' => 'snake-night']);
    eventSearchIn($a, 'Snakexcase Night', ['slug' => 'snakex-night']);

    expect(eventSearchTitles(eventSearchJson($admin, 'q='.urlencode('100%')), 'event'))->toBe(['100% Party'])
        ->and(eventSearchTitles(eventSearchJson($admin, 'q='.urlencode('e_c')), 'event'))->toBe(['Snake_case Night'])
        ->and(eventSearchTitles(eventSearchJson($admin, 'q='.urlencode('0%')), 'event'))->toBe(['100% Party'])
        ->and(eventSearchTitles(eventSearchJson($admin, 'q='.urlencode('e_')), 'event'))->toBe(['Snake_case Night']);
});

it('puts an event whose id or slug is the term on top, flagged exact', function (): void {
    [, $admin, $a] = eventSearchSetup();
    $target = eventSearchIn($a, 'Zeta Cup', ['slug' => 'zeta']);
    eventSearchIn($a, 'Zeta Cup Qualifier', ['slug' => 'zeta-qualifier']);

    $bySlug = eventSearchJson($admin, 'q=zeta');
    $byId = eventSearchJson($admin, 'q='.$target->getKey());

    expect($bySlug['groups'][0]['results'][0]['title'])->toBe('Zeta Cup')
        ->and($bySlug['groups'][0]['results'][0]['exact'])->toBeTrue()
        ->and($bySlug['groups'][0]['results'][1]['exact'])->toBeFalse()
        ->and(array_column($byId['groups'][0]['results'], 'id'))->toBe([$target->getKey()]);
});

it('shows a brand-level person with roles on two brands only the active brand\'s events', function (): void {
    [, , $a, $b] = eventSearchSetup();
    $user = brandConsoleUser($a, ['platform.access-admin', 'event.view-events']);
    brandConsoleUser($b, ['platform.access-admin', 'event.view-events'], $user);
    eventSearchIn($a, 'Alpha Open');
    eventSearchIn($b, 'Beta Open');

    expect(eventSearchTitles(eventSearchJson($user, 'q=open', [ConsoleSelection::SESSION_BRAND => $a->getKey()]), 'event'))->toBe(['Alpha Open'])
        ->and(eventSearchTitles(eventSearchJson($user, 'q=open', [ConsoleSelection::SESSION_BRAND => $b->getKey()]), 'event'))->toBe(['Beta Open']);
});

it('keeps an operator-level person inside their own operator', function (): void {
    [, $admin, $a, $b] = eventSearchSetup();
    $foreign = Brand::factory()->create(['slug' => 'ev-search-foreign', 'operator_id' => Operator::factory()]);
    eventSearchIn($a, 'Mine Open');
    eventSearchIn($b, 'Also Mine Open');
    eventSearchIn($foreign, 'Foreign Open');

    $titles = eventSearchTitles(eventSearchJson($admin, 'q=open'), 'event');

    expect($titles)->toContain('Mine Open', 'Also Mine Open')
        ->and($titles)->not->toContain('Foreign Open');
});

it('narrows to the picked brand and the picked event, never wider', function (): void {
    [, $admin, $a, $b] = eventSearchSetup();
    $one = eventSearchIn($a, 'Pick One Open');
    eventSearchIn($a, 'Pick Two Open');
    eventSearchIn($b, 'Pick Three Open');

    $everywhere = eventSearchTitles(eventSearchJson($admin, 'q=open'), 'event');
    $brand = eventSearchTitles(eventSearchJson($admin, 'q=open&scope=brand', [ConsoleSelection::SESSION_BRAND => $a->getKey()]), 'event');
    $event = eventSearchTitles(eventSearchJson($admin, 'q=open&scope=event', [ConsoleSelection::SESSION_BRAND => $a->getKey(), ConsoleSelection::SESSION_EVENT => $one->getKey()]), 'event');

    expect($everywhere)->toContain('Pick One Open', 'Pick Two Open', 'Pick Three Open')
        ->and($brand)->toEqualCanonicalizing(['Pick One Open', 'Pick Two Open'])
        ->and($event)->toBe(['Pick One Open']);

    // An event of the other brand picked beside brand A: nothing of B comes back.
    $mismatch = eventSearchTitles(eventSearchJson($admin, 'q=open&scope=event', [ConsoleSelection::SESSION_BRAND => $a->getKey(), ConsoleSelection::SESSION_EVENT => eventSearchIn($b, 'Pick Four Open')->getKey()]), 'event');
    expect($mismatch)->toBe([]);
});

it('offers no group to a person without the capability', function (): void {
    [, $admin] = eventSearchSetup(['platform.access-admin', 'event.view-venues']);
    eventSearchIn(Brand::query()->where('slug', 'ev-search-a')->firstOrFail(), 'Hidden Open');

    $answer = eventSearchJson($admin, 'q=open');

    expect(eventSearchTitles($answer, 'event'))->toBe([])
        ->and($answer['incomplete'])->toBeFalse();
});

it('links venues to the edit page only for a person who may manage venues', function (): void {
    [, $reader, $a] = eventSearchSetup();
    app(BrandContext::class)->set($a);
    $venue = Venue::factory()->create(['name' => 'Grand Hall', 'city' => 'Kiel', 'address_line1' => 'Hafenstr. 1']);

    $row = eventSearchJson($reader, 'q=grand')['groups'][0]['results'][0];

    expect($row['title'])->toBe('Grand Hall')
        ->and($row['subtitle'])->toBe('Hafenstr. 1, Kiel')
        ->and($row['url'])->toBe('/admin/venues?search=Grand%20Hall');

    // The link opens for the person who got it.
    test()->actingAs($reader)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
    app()->forgetScopedInstances();

    $manager = brandConsoleUser($a, ['platform.access-admin', 'event.view-venues', 'event.manage-venues']);
    $row = eventSearchJson($manager, 'q=grand', [ConsoleSelection::SESSION_BRAND => $a->getKey()])['groups'][0]['results'][0];

    expect($row['url'])->toBe('/admin/venues/'.$venue->getKey().'/edit');
    test()->actingAs($manager)->withSession([ConsoleSelection::SESSION_BRAND => $a->getKey()])->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
});

it('opens the event page a result links to', function (): void {
    [, $admin, $a] = eventSearchSetup();
    eventSearchIn($a, 'Linked Open');

    $row = eventSearchJson($admin, 'q=linked')['groups'][0]['results'][0];

    test()->actingAs($admin)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
});

it('finds an event by a word in its description, with a plain excerpt, and by no near-miss slug', function (): void {
    [, $admin, $a] = eventSearchSetup();
    eventSearchIn($a, 'Summer LAN', ['slug' => 'zz-9k3r-2026', 'description' => "Bring your **own** headset and a [map](https://example.org).\n\nParking at the Müller hall."]);

    $rows = eventSearchJson($admin, 'q=headset')['groups'][0]['results'];

    expect(array_column($rows, 'title'))->toBe(['Summer LAN'])
        ->and($rows[0]['snippet'])->toBe('Bring your own headset and a map. Parking at the Müller hall.')
        ->and(eventSearchTitles(eventSearchJson($admin, 'q=muller'), 'event'))->toBe(['Summer LAN'])
        ->and(eventSearchTitles(eventSearchJson($admin, 'q=zz-9k3r-2027'), 'event'))->toBe([]);
});
