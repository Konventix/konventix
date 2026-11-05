<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Static pages in the console search (#677, D-SRC-09): title and slug, read
 * through the page list's `StaticPagesAdminQuery`.
 */
const STATIC_PAGE_SEARCH_HOST = 'admin.pagesearch.test';

/** @return array{0: Brand, 1: Brand, 2: Operator, 3: object} */
function staticPageSearchWorld(array $permissions = ['platform.view-static-pages', 'platform.manage-static-pages']): array
{
    $a = Brand::factory()->create(['slug' => 'pg-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['slug' => 'pg-search-b', 'name' => 'Beta', 'operator_id' => $a->operator_id]);
    [$operator, $admin] = dashboardConsoleOperator($permissions, STATIC_PAGE_SEARCH_HOST);

    return [$a, $b, $operator, $admin];
}

/** @param  array<string, mixed>  $attributes */
function staticPageSearchPage(Brand $brand, string $title, array $attributes = []): StaticPage
{
    $page = StaticPage::factory()->make(['title' => $title, ...$attributes]);
    $page->brand_id = $brand->getKey();
    $page->save();

    return $page;
}

/** @return list<array<string, mixed>> */
function staticPageSearchRows(object $user, string $query, array $session = []): array
{
    $answer = test()->actingAs($user)->withSession($session)
        ->postJson('http://'.STATIC_PAGE_SEARCH_HOST.'/admin/search/results', searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    foreach ($answer['groups'] as $group) {
        if ($group['type'] === 'static-page') {
            return $group['results'];
        }
    }

    expect($answer['incomplete'])->toBeFalse();

    return [];
}

it('finds a page by title or slug and shows its slug, brand and state', function (): void {
    [$a, , , $admin] = staticPageSearchWorld();
    $page = staticPageSearchPage($a, 'House rules', ['slug' => 'house-rules', 'published_at' => now()]);
    staticPageSearchPage($a, 'Venue map', ['slug' => 'getting-here']);

    foreach (['house', 'HOUSE-RULES'] as $term) {
        expect(array_column(staticPageSearchRows($admin, 'q='.$term), 'title'))->toBe(['House rules']);
    }

    expect(array_column(staticPageSearchRows($admin, 'q=getting'), 'title'))->toBe(['Venue map'])
        ->and(staticPageSearchRows($admin, 'q=house')[0])->toMatchArray([
            'id' => $page->getKey(),
            'type' => 'static-page',
            'subtitle' => 'house-rules · Alpha',
            'badge' => 'Published',
            'badgeState' => 'ok',
            'url' => '/admin/pages/'.$page->getKey().'/edit',
            'personal' => false,
        ])
        ->and(staticPageSearchRows($admin, 'q=venue')[0]['badge'])->toBe('Draft')
        ->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('gives a person without the capability no group and no error', function (): void {
    [$a, , , $admin] = staticPageSearchWorld([]);
    staticPageSearchPage($a, 'Hidden page');

    expect(staticPageSearchRows($admin, 'q=hidden'))->toBe([]);
});

it('opens the editor for a person who may only view pages, as the list does', function (): void {
    [$a, , , $admin] = staticPageSearchWorld(['platform.view-static-pages']);
    $page = staticPageSearchPage($a, 'Viewable page');

    $url = staticPageSearchRows($admin, 'q=viewable')[0]['url'];

    expect($url)->toBe("/admin/pages/{$page->getKey()}/edit");
    $this->actingAs($admin)->get('http://'.STATIC_PAGE_SEARCH_HOST.$url)->assertOk();
});

it('stays inside the brands in reach and the picked brand, even for an identical title', function (): void {
    [$a, $b, , $admin] = staticPageSearchWorld();
    $foreign = Brand::factory()->create(['slug' => 'pg-search-foreign', 'operator_id' => Operator::factory()]);
    $forA = staticPageSearchPage($a, 'Twin page', ['slug' => 'twin-a']);
    $forB = staticPageSearchPage($b, 'Twin page', ['slug' => 'twin-b']);
    staticPageSearchPage($foreign, 'Twin page', ['slug' => 'twin-f']);

    expect(array_column(staticPageSearchRows($admin, 'q=twin'), 'id'))->toEqualCanonicalizing([$forA->getKey(), $forB->getKey()])
        ->and(array_column(staticPageSearchRows($admin, 'q=twin&scope=brand', [ConsoleSelection::SESSION_BRAND => $a->getKey()]), 'id'))->toBe([$forA->getKey()]);
});

it('keeps its rows when an event is picked', function (): void {
    [$a, , , $admin] = staticPageSearchWorld();
    $page = staticPageSearchPage($a, 'Wide page');

    $rows = staticPageSearchRows($admin, 'q=wide&scope=event', [
        ConsoleSelection::SESSION_BRAND => $a->getKey(),
        ConsoleSelection::SESSION_EVENT => '01event',
    ]);

    expect(array_column($rows, 'id'))->toBe([$page->getKey()]);
});

it('treats % and _ in the term as themselves', function (): void {
    [$a, , , $admin] = staticPageSearchWorld();
    staticPageSearchPage($a, '100% page', ['slug' => 'hundred-a']);
    staticPageSearchPage($a, '100 page', ['slug' => 'hundred-b']);
    staticPageSearchPage($a, 'Snake_page', ['slug' => 'snake-a']);
    staticPageSearchPage($a, 'Snakexpage', ['slug' => 'snake-b']);

    expect(array_column(staticPageSearchRows($admin, 'q='.urlencode('0%')), 'title'))->toBe(['100% page'])
        ->and(array_column(staticPageSearchRows($admin, 'q='.urlencode('e_p')), 'title'))->toBe(['Snake_page']);
});

it('links to an edit page the person can open', function (): void {
    [$a, , , $admin] = staticPageSearchWorld();
    staticPageSearchPage($a, 'Open page');

    $url = staticPageSearchRows($admin, 'q=open')[0]['url'];

    $this->actingAs($admin)->get('http://'.STATIC_PAGE_SEARCH_HOST.$url)->assertOk();
});

it('answers with the same number of queries for one hit and for many', function (): void {
    [$a, , , $admin] = staticPageSearchWorld();
    staticPageSearchPage($a, 'Budget page 0', ['slug' => 'budget-0']);

    $count = function () use ($admin): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        staticPageSearchRows($admin, 'q=budget');

        return $queries;
    };

    $count();
    $few = $count();

    foreach (range(1, 5) as $n) {
        staticPageSearchPage($a, "Budget page {$n}", ['slug' => "budget-{$n}"]);
    }

    expect(staticPageSearchRows($admin, 'q=budget'))->toHaveCount(6)
        ->and($count())->toBe($few);
});
