<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Event\Models\Event;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Laravel\Pennant\Feature;

/**
 * Galleries in the console search (#677): the galleries list's own Query,
 * by name, linking to the edit page its one capability opens.
 */
function gallerySearchSetup(array $permissions = ['platform.access-admin', 'gallery.manage-galleries']): array
{
    [$operator, $admin] = eventsAdminOperator($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'gal-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'gal-search-b', 'name' => 'Beta']);

    foreach ([$a, $b] as $brand) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName('gallery'));
    }

    return [$operator, $admin, $a, $b];
}

function gallerySearchIn(Brand $brand, string $name, array $attributes = []): Gallery
{
    app(BrandContext::class)->set($brand);

    return Gallery::factory()->create(['name' => $name, ...$attributes]);
}

/** @param array<string, mixed> $session */
function gallerySearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson('http://admin.eventsadmin.test/admin/search/results', searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    expect($json['incomplete'])->toBeFalse();

    return $json;
}

/** @return list<array<string, mixed>> */
function gallerySearchRows(array $answer): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === 'gallery') {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function gallerySearchTitles(array $answer): array
{
    return array_column(gallerySearchRows($answer), 'title');
}

it('finds a gallery by name and shows what the list shows, linking to its edit page', function (): void {
    [, $admin, $a] = gallerySearchSetup();
    $gallery = gallerySearchIn($a, 'Summer LAN Photos');

    $answer = gallerySearchJson($admin, 'q=summer+lan');
    $row = gallerySearchRows($answer)[0];

    expect(gallerySearchTitles($answer))->toBe(['Summer LAN Photos'])
        ->and($answer['groups'][0]['label'])->toBe('Galleries')
        ->and($row)->toMatchArray([
            'id' => $gallery->getKey(),
            'url' => '/admin/galleries/'.$gallery->getKey().'/edit',
            'subtitle' => 'Everyone · 0 images · Alpha',
            'badge' => 'Draft',
            'personal' => false,
        ]);

    // The link opens for the person who got it.
    test()->actingAs($admin)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
});

it('offers no group to a person without the capability', function (): void {
    [, $admin, $a] = gallerySearchSetup(['platform.access-admin']);
    gallerySearchIn($a, 'Hidden Gallery');

    expect(gallerySearchJson($admin, 'q=hidden')['groups'])->toBe([]);
});

it('stays inside the brands of the person, including another brand\'s identically named gallery', function (): void {
    [, $admin, $a, $b] = gallerySearchSetup();
    $mine = brandConsoleUser($a, ['platform.access-admin', 'gallery.manage-galleries']);
    $onA = gallerySearchIn($a, 'Finals Night');
    $onB = gallerySearchIn($b, 'Finals Night');

    expect(array_column(gallerySearchRows(gallerySearchJson($mine, 'q=finals')), 'id'))->toBe([$onA->getKey()])
        ->and(array_column(gallerySearchRows(gallerySearchJson($admin, 'q=finals')), 'id'))->toEqualCanonicalizing([$onA->getKey(), $onB->getKey()])
        ->and(array_column(gallerySearchRows(gallerySearchJson($admin, 'q=finals&scope=brand', [ConsoleSelection::SESSION_BRAND => $b->getKey()])), 'id'))->toBe([$onB->getKey()]);
});

it('is not found where the brand has the module off', function (): void {
    [, $admin, $a, $b] = gallerySearchSetup();
    gallerySearchIn($a, 'Gated Gallery');
    gallerySearchIn($b, 'Gated Gallery');
    Feature::for($b)->deactivate(app(ModuleGate::class)->featureName('gallery'));

    expect(array_column(gallerySearchRows(gallerySearchJson($admin, 'q=gated')), 'title'))->toBe(['Gated Gallery']);
});

it('treats % and _ in the term as themselves', function (): void {
    [, $admin, $a] = gallerySearchSetup();
    gallerySearchIn($a, '100% Party');
    gallerySearchIn($a, '100 Party');
    gallerySearchIn($a, 'Snake_case Night');
    gallerySearchIn($a, 'Snakexcase Night');

    expect(gallerySearchTitles(gallerySearchJson($admin, 'q='.urlencode('100%'))))->toBe(['100% Party'])
        ->and(gallerySearchTitles(gallerySearchJson($admin, 'q='.urlencode('e_c'))))->toBe(['Snake_case Night']);
});

it('asks the database the same number of questions for one hit and for many', function (): void {
    [, $admin, $a] = gallerySearchSetup();
    $count = function () use ($admin): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        gallerySearchJson($admin, 'q=budget');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    gallerySearchIn($a, 'Budget 1');
    $count();
    $one = $count();
    foreach (range(2, 9) as $n) {
        gallerySearchIn($a, "Budget {$n}");
    }

    expect($count())->toBe($one);
});

it('narrows to the picked event\'s galleries and leaves the rest out', function (): void {
    [, $admin, $a] = gallerySearchSetup();
    app(BrandContext::class)->set($a);
    $event = Event::factory()->create();
    $inEvent = gallerySearchIn($a, 'Event Gallery One', ['event_id' => $event->getKey()]);
    gallerySearchIn($a, 'Event Gallery Two');

    $answer = gallerySearchJson($admin, 'q=event+gallery&scope=event', [ConsoleSelection::SESSION_BRAND => $a->getKey(), ConsoleSelection::SESSION_EVENT => $event->getKey()]);

    expect(array_column(gallerySearchRows($answer), 'id'))->toBe([$inEvent->getKey()]);
});
