<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\Permission as ContentPermission;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Content entries in the console search (#677, D-SRC-09): title and slug,
 * read through the editorial list's `EntriesQuery`.
 */

/** @return array{0: Brand, 1: Brand, 2: Operator, 3: object} */
function contentSearchWorld(?array $permissions = null): array
{
    $a = Brand::factory()->create(['slug' => 'cnt-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['slug' => 'cnt-search-b', 'name' => 'Beta', 'operator_id' => $a->operator_id]);
    [$operator, $admin] = contentConsoleOperator($a, $permissions);

    return [$a, $b, $operator, $admin];
}

/** @param  array<string, mixed>  $attributes */
function contentSearchEntry(Brand $brand, string $title, array $attributes = []): ContentEntry
{
    app(BrandContext::class)->set($brand);

    return ContentEntry::factory()->create(['title' => $title, ...$attributes]);
}

/** @return list<array<string, mixed>> */
function contentSearchRows(object $user, Operator $operator, string $query, array $session = []): array
{
    $answer = test()->actingAs($user)->withSession($session)
        ->postJson("http://{$operator->admin_host}/admin/search/results", searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    foreach ($answer['groups'] as $group) {
        if ($group['type'] === 'content-entry') {
            return $group['results'];
        }
    }

    expect($answer['incomplete'])->toBeFalse();

    return [];
}

it('finds an entry by title or slug and shows its slug, type and state', function (): void {
    [$a, , $operator, $admin] = contentSearchWorld();
    $entry = contentSearchEntry($a, 'Doors open at ten', ['slug' => 'doors-open', 'type' => ContentType::Announcement])->forceFill(['state' => 'published', 'published_at' => now()]);
    $entry->save();

    foreach (['doors', 'DOORS-OPEN'] as $term) {
        expect(array_column(contentSearchRows($admin, $operator, 'q='.$term), 'title'))->toBe(['Doors open at ten']);
    }

    expect(contentSearchRows($admin, $operator, 'q=doors')[0])->toMatchArray([
        'id' => $entry->getKey(),
        'type' => 'content-entry',
        'subtitle' => 'doors-open · Announcement · Alpha',
        'badge' => 'Published',
        'badgeState' => 'ok',
        'url' => '/admin/content/'.$entry->getKey().'/edit',
        'personal' => false,
    ])->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('finds a word that is only in the body or the teaser, with a plain excerpt (D-SRC-05)', function (): void {
    [$a, , $operator, $admin] = contentSearchWorld();
    contentSearchEntry($a, 'Plain title', [
        'body' => "# Heading\n\nBring **a pineapple** and a [map](https://example.org/x) for the <b>Müller</b> stand.\n\n- list item",
        'teaser' => 'A mango teaser',
    ]);

    $row = contentSearchRows($admin, $operator, 'q=pineapple')[0];

    expect($row['title'])->toBe('Plain title')
        ->and($row['snippet'])->toContain('Bring a pineapple and a map for the Müller stand.')
        ->and($row['snippet'])->not->toMatch('/[*#<>\[\]]|https?:/')
        ->and(contentSearchRows($admin, $operator, 'q=mango')[0]['snippet'])->toBe('A mango teaser')
        // A half-typed last word still matches, an accent is not required.
        ->and(array_column(contentSearchRows($admin, $operator, 'q=pinea'), 'title'))->toBe(['Plain title'])
        ->and(array_column(contentSearchRows($admin, $operator, 'q=muller'), 'title'))->toBe(['Plain title']);
});

it('shows a body match exactly where the list shows the entry, and nowhere else', function (): void {
    [$a, $b, $operator, $admin] = contentSearchWorld();
    contentSearchEntry($a, 'Mine', ['body' => 'The secret zebra plan.']);
    contentSearchEntry($b, 'Not mine', ['body' => 'The secret zebra plan.']);

    // Brand B is outside a brand-level person's reach: its body leaks nothing.
    $brandLevel = brandConsoleUser($a, ['platform.access-admin', ...array_map(static fn (ContentPermission $case): string => $case->value, ContentPermission::cases())]);

    expect(array_column(contentSearchRows($brandLevel, $operator, 'q=zebra'), 'title'))->toBe(['Mine'])
        ->and(array_column(contentSearchRows($admin, $operator, 'q=zebra'), 'title'))->toEqualCanonicalizing(['Mine', 'Not mine']);
});

it('offers a body match to nobody who may not search content at all', function (): void {
    [$a, , $operator, $nobody] = contentSearchWorld(['platform.access-admin']);
    contentSearchEntry($a, 'Hidden', ['body' => 'The secret zebra plan.']);

    expect(contentSearchRows($nobody, $operator, 'q=zebra'))->toBe([]);
});

it('gives a person without the capability no group and no error', function (): void {
    [$a, , $operator, $admin] = contentSearchWorld(['platform.access-admin']);
    contentSearchEntry($a, 'Hidden entry');

    expect(contentSearchRows($admin, $operator, 'q=hidden'))->toBe([]);
});

it('opens the list filtered to the entry for a person who may only view entries', function (): void {
    [$a, , $operator, $admin] = contentSearchWorld(['platform.access-admin', 'content.view-entries']);
    $entry = contentSearchEntry($a, 'Viewable entry');

    $url = contentSearchRows($admin, $operator, 'q=viewable')[0]['url'];

    expect($url)->toBe('/admin/content?search=Viewable%20entry');
    $this->actingAs($admin)->get("http://{$operator->admin_host}{$url}")->assertOk();
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/content/{$entry->getKey()}/edit")->assertForbidden();
});

it('stays inside the brands in reach and the picked brand, even for an identical title', function (): void {
    [$a, $b, $operator, $admin] = contentSearchWorld();
    $foreign = Brand::factory()->create(['slug' => 'cnt-search-foreign', 'operator_id' => Operator::factory()]);
    $forA = contentSearchEntry($a, 'Twin entry');
    $forB = contentSearchEntry($b, 'Twin entry');
    contentSearchEntry($foreign, 'Twin entry');

    expect(array_column(contentSearchRows($admin, $operator, 'q=twin'), 'id'))->toEqualCanonicalizing([$forA->getKey(), $forB->getKey()])
        ->and(array_column(contentSearchRows($admin, $operator, 'q=twin&scope=brand', [ConsoleSelection::SESSION_BRAND => $b->getKey()]), 'id'))->toBe([$forB->getKey()]);
});

it('keeps its rows when an event is picked, since the list has no event filter', function (): void {
    [$a, , $operator, $admin] = contentSearchWorld();
    $entry = contentSearchEntry($a, 'Wide entry');

    $rows = contentSearchRows($admin, $operator, 'q=wide&scope=event', [
        ConsoleSelection::SESSION_BRAND => $a->getKey(),
        ConsoleSelection::SESSION_EVENT => '01event',
    ]);

    expect(array_column($rows, 'id'))->toBe([$entry->getKey()]);
});

it('treats % and _ in the term as themselves', function (): void {
    [$a, , $operator, $admin] = contentSearchWorld();
    contentSearchEntry($a, '100% sure', ['slug' => 'hundred-a']);
    contentSearchEntry($a, '100 sure', ['slug' => 'hundred-b']);
    contentSearchEntry($a, 'Snake_post', ['slug' => 'snake-a']);
    contentSearchEntry($a, 'Snakexpost', ['slug' => 'snake-b']);

    expect(array_column(contentSearchRows($admin, $operator, 'q='.urlencode('0%')), 'title'))->toBe(['100% sure'])
        ->and(array_column(contentSearchRows($admin, $operator, 'q='.urlencode('e_p')), 'title'))->toBe(['Snake_post']);
});

it('links to an edit page the person can open', function (): void {
    [$a, , $operator, $admin] = contentSearchWorld();
    contentSearchEntry($a, 'Open entry');

    $url = contentSearchRows($admin, $operator, 'q=open')[0]['url'];

    $this->actingAs($admin)->get("http://{$operator->admin_host}{$url}")->assertOk();
});

it('answers with the same number of queries for one hit and for many', function (): void {
    [$a, , $operator, $admin] = contentSearchWorld();
    contentSearchEntry($a, 'Budget entry 0');

    $count = function () use ($admin, $operator): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        contentSearchRows($admin, $operator, 'q=budget');

        return $queries;
    };

    $count();
    $few = $count();

    foreach (range(1, 5) as $n) {
        contentSearchEntry($a, "Budget entry {$n}");
    }

    expect(contentSearchRows($admin, $operator, 'q=budget'))->toHaveCount(6)
        ->and($count())->toBe($few);
});

it('answers any term, whatever syntax it carries, without an error and as plain characters', function (): void {
    [$a, , $operator, $admin] = contentSearchWorld();
    contentSearchEntry($a, 'Save 100% today snake_case', ['body' => 'Spend the time with names & other tricks.']);
    contentSearchEntry($a, 'Save 1000 today snakeXcase', ['body' => 'Spend the time well.']);

    // Symbols are literal and only the title and slug are read for them; words reach the body.
    expect(array_column(contentSearchRows($admin, $operator, 'q='.urlencode('100%')), 'title'))->toBe(['Save 100% today snake_case'])
        ->and(array_column(contentSearchRows($admin, $operator, 'q='.urlencode('e_c')), 'title'))->toBe(['Save 100% today snake_case'])
        ->and(array_column(contentSearchRows($admin, $operator, 'q='.urlencode('"time with"')), 'title'))->toBe(['Save 100% today snake_case'])
        ->and(array_column(contentSearchRows($admin, $operator, 'q='.urlencode('time -with')), 'title'))->toBe(['Save 1000 today snakeXcase']);

    foreach (['foo & bar', 'foo | !bar', '(foo', 'foo)', ':*', 'foo:*', '<->', "'", '"', '"open', '\\', "' or 1=1 --", '-', 'or', '& |', '!!!', '%', '_', 'a:b c:d'] as $term) {
        test()->actingAs($admin)->postJson("http://{$operator->admin_host}/admin/search/results", ['q' => $term])->assertOk()->assertJsonPath('incomplete', false);
        app()->forgetScopedInstances();
    }
});
