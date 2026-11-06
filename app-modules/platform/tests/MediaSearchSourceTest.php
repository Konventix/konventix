<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Library files in the console search (#677): the media list's own Query,
 * file name only, library files only, no storage path in a row.
 */
function mediaSearchSetup(array $permissions = ['platform.access-admin', 'platform.view-media']): array
{
    [$operator, $admin] = eventsAdminOperator($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'media-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'media-search-b', 'name' => 'Beta']);

    return [$operator, $admin, $a, $b];
}

function mediaSearchIn(Brand $brand, string $filename, MediaAccess $access = MediaAccess::Library): MediaItem
{
    app(BrandContext::class)->set($brand);

    $item = MediaItem::factory()->make(['original_filename' => $filename]);
    $item->forceFill(['access' => $access->value])->save();

    return $item;
}

/** @param array<string, mixed> $session */
function mediaSearchJson(object $user, string $query, array $session = []): array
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
function mediaSearchRows(array $answer): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === 'media') {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function mediaSearchTitles(array $answer): array
{
    return array_column(mediaSearchRows($answer), 'title');
}

it('finds a library file by its name and links to the library with that search applied', function (): void {
    [, $admin, $a] = mediaSearchSetup();
    $item = mediaSearchIn($a, 'banner-spring.png');

    $answer = mediaSearchJson($admin, 'q=spring');
    $row = mediaSearchRows($answer)[0];

    expect(mediaSearchTitles($answer))->toBe(['banner-spring.png'])
        ->and($answer['groups'][0]['label'])->toBe('Media')
        ->and($row)->toMatchArray([
            'id' => $item->getKey(),
            'url' => '/admin/media?search=banner-spring.png&brand='.$a->getKey(),
            'subtitle' => 'image/png · Alpha',
            'personal' => false,
        ])
        // No storage path or disk in a row.
        ->and(json_encode($row))->not->toContain('factory/')
        ->and(json_encode($row))->not->toContain($item->path);

    // The library the link opens lists that file for the person.
    $page = test()->actingAs($admin)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
    app()->forgetScopedInstances();
    expect(collect($page->viewData('page')['props']['media']['data'])->pluck('id')->all())->toBe([$item->getKey()]);
});

it('finds only library files, not protected or public images', function (): void {
    [, $admin, $a] = mediaSearchSetup();
    mediaSearchIn($a, 'kept-library.png');
    mediaSearchIn($a, 'kept-protected.png', MediaAccess::Protected);
    mediaSearchIn($a, 'kept-public.png', MediaAccess::Public);

    expect(mediaSearchTitles(mediaSearchJson($admin, 'q=kept')))->toBe(['kept-library.png']);
});

it('offers no group to a person without the capability', function (): void {
    [, $admin, $a] = mediaSearchSetup(['platform.access-admin']);
    mediaSearchIn($a, 'hidden-file.png');

    $answer = mediaSearchJson($admin, 'q=hidden');

    expect($answer['groups'])->toBe([]);
});

it('stays inside the brands of the person, including another brand\'s identically named file', function (): void {
    [, $admin, $a, $b] = mediaSearchSetup();
    $mine = brandConsoleUser($a, ['platform.access-admin', 'platform.view-media']);
    $onA = mediaSearchIn($a, 'logo-same.png');
    $onB = mediaSearchIn($b, 'logo-same.png');

    $rows = mediaSearchRows(mediaSearchJson($mine, 'q=logo-same'));

    expect(array_column($rows, 'id'))->toBe([$onA->getKey()])
        ->and(array_column(mediaSearchRows(mediaSearchJson($admin, 'q=logo-same')), 'id'))->toEqualCanonicalizing([$onA->getKey(), $onB->getKey()])
        ->and(array_column(mediaSearchRows(mediaSearchJson($admin, 'q=logo-same&scope=brand', [ConsoleSelection::SESSION_BRAND => $b->getKey()])), 'id'))->toBe([$onB->getKey()]);
});

it('treats % and _ in the term as themselves', function (): void {
    [, $admin, $a] = mediaSearchSetup();
    mediaSearchIn($a, 'sale-100%.png');
    mediaSearchIn($a, 'sale-100.png');
    mediaSearchIn($a, 'snake_case.png');
    mediaSearchIn($a, 'snakexcase.png');

    expect(mediaSearchTitles(mediaSearchJson($admin, 'q='.urlencode('100%'))))->toBe(['sale-100%.png'])
        ->and(mediaSearchTitles(mediaSearchJson($admin, 'q='.urlencode('e_c'))))->toBe(['snake_case.png']);
});

it('asks the database the same number of questions for one hit and for many', function (): void {
    [, $admin, $a] = mediaSearchSetup();
    $count = function () use ($admin): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        mediaSearchJson($admin, 'q=budget');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    mediaSearchIn($a, 'budget-1.png');
    $count();
    $one = $count();
    foreach (range(2, 9) as $n) {
        mediaSearchIn($a, "budget-{$n}.png");
    }

    expect($count())->toBe($one);
});
