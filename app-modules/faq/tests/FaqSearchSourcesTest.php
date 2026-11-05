<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Faq\Enums\FaqVisibility;
use Konventix\Faq\Enums\Permission as FaqPermission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * FAQ questions and categories in the console search (#677, D-SRC-09): the
 * question and the category name, read through the Query of each editor. The
 * answer is long text for the full-text slice.
 */

/** @return array{0: Brand, 1: Brand, 2: Operator, 3: object} */
function faqSearchWorld(?array $permissions = null): array
{
    $a = Brand::factory()->create(['slug' => 'faq-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['slug' => 'faq-search-b', 'name' => 'Beta', 'operator_id' => $a->operator_id]);

    foreach ([$a, $b] as $brand) {
        test()->activateModule('faq', $brand);
    }

    [$operator, $admin] = faqConsoleOperator($a, $permissions);

    return [$a, $b, $operator, $admin];
}

/** @param  array<string, mixed>  $attributes */
function faqSearchCategory(Brand $brand, string $title, array $attributes = []): FaqCategory
{
    app(BrandContext::class)->set($brand);

    return faqCategory(['title' => $title, ...$attributes]);
}

/** @param  array<string, mixed>  $attributes */
function faqSearchEntry(Brand $brand, FaqCategory $category, string $question, array $attributes = []): FaqEntry
{
    app(BrandContext::class)->set($brand);

    return faqEntry($category, ['question' => $question, ...$attributes]);
}

/** @return list<array<string, mixed>> */
function faqSearchRows(object $user, Operator $operator, string $type, string $query, array $session = []): array
{
    $answer = test()->actingAs($user)->withSession($session)
        ->postJson("http://{$operator->admin_host}/admin/search/results", searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    foreach ($answer['groups'] as $group) {
        if ($group['type'] === $type) {
            return $group['results'];
        }
    }

    expect($answer['incomplete'])->toBeFalse();

    return [];
}

it('finds a question by its text and a category by its name, and shows what the editors show', function (): void {
    [$a, , $operator, $admin] = faqSearchWorld();
    $category = faqSearchCategory($a, 'Arrival', ['slug' => 'arrival'])->forceFill(['published_at' => now()]);
    $category->save();
    $entry = faqSearchEntry($a, $category, 'Where do I park?', ['published_at' => now(), 'answer' => 'Behind the hall.']);
    faqSearchEntry($a, $category, 'Is there food?', ['visibility' => 'members']);

    expect(faqSearchRows($admin, $operator, 'faq-entry', 'q=park')[0])->toMatchArray([
        'id' => $entry->getKey(),
        'type' => 'faq-entry',
        'title' => 'Where do I park?',
        'subtitle' => 'Arrival',
        'badge' => 'Published',
        'badgeState' => 'ok',
        'url' => '/admin/faq/entries/'.$entry->getKey().'/edit',
        'personal' => false,
    ]);

    $members = faqSearchRows($admin, $operator, 'faq-entry', 'q=food')[0];
    expect($members['subtitle'])->toBe('Arrival · Members only')
        ->and($members['badge'])->toBe('Draft');

    expect(faqSearchRows($admin, $operator, 'faq-category', 'q=arriv')[0])->toMatchArray([
        'id' => $category->getKey(),
        'type' => 'faq-category',
        'title' => 'Arrival',
        'subtitle' => 'arrival',
        'badge' => 'Published',
        'url' => '/admin/faq/categories/'.$category->getKey().'/edit',
    ])->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('finds a word that is only in the answer, with a plain excerpt (D-SRC-05)', function (): void {
    [$a, , $operator, $admin] = faqSearchWorld();
    faqSearchEntry($a, faqSearchCategory($a, 'General'), 'Plain question?', ['answer' => "Ask the **pineapple** [guild](https://example.org) at the Weiß desk.\n\n> quoted"]);

    $row = faqSearchRows($admin, $operator, 'faq-entry', 'q=pineapple')[0];

    expect($row['title'])->toBe('Plain question?')
        ->and($row['snippet'])->toBe('Ask the pineapple guild at the Weiß desk. quoted')
        ->and(array_column(faqSearchRows($admin, $operator, 'faq-entry', 'q=weiss'), 'title'))->toBe(['Plain question?'])
        ->and(array_column(faqSearchRows($admin, $operator, 'faq-entry', 'q=pineap'), 'title'))->toBe(['Plain question?']);
});

it('keeps a member-only answer behind the same Query as the question', function (): void {
    [$a, $b, $operator, $admin] = faqSearchWorld();
    $admin = brandConsoleUser($a, ['platform.access-admin', ...array_map(static fn (FaqPermission $case): string => $case->value, FaqPermission::cases())]);
    faqSearchEntry($b, faqSearchCategory($b, 'Elsewhere'), 'Other brand?', ['answer' => 'The zebra answer', 'visibility' => FaqVisibility::Members]);
    faqSearchEntry($a, faqSearchCategory($a, 'Here'), 'This brand?', ['answer' => 'The zebra answer', 'visibility' => FaqVisibility::Members]);

    expect(array_column(faqSearchRows($admin, $operator, 'faq-entry', 'q=zebra'), 'title'))->toBe(['This brand?']);
});

it('gives a person without the capability no group and no error', function (): void {
    [$a, , $operator, $admin] = faqSearchWorld(['platform.access-admin']);
    faqSearchEntry($a, faqSearchCategory($a, 'Hidden category'), 'Hidden question?');

    expect(faqSearchRows($admin, $operator, 'faq-entry', 'q=hidden'))->toBe([])
        ->and(faqSearchRows($admin, $operator, 'faq-category', 'q=hidden'))->toBe([]);
});

it('stays inside the brands in reach and the picked brand, even for an identical name', function (): void {
    [$a, $b, $operator, $admin] = faqSearchWorld();
    $foreign = Brand::factory()->create(['slug' => 'faq-search-foreign', 'operator_id' => Operator::factory()]);
    $this->activateModule('faq', $foreign);
    $entries = [];
    $categories = [];

    foreach ([$a, $b, $foreign] as $brand) {
        $category = faqSearchCategory($brand, 'Twin category');
        $categories[$brand->slug] = $category->getKey();
        $entries[$brand->slug] = faqSearchEntry($brand, $category, 'Twin question?')->getKey();
    }

    expect(array_column(faqSearchRows($admin, $operator, 'faq-entry', 'q=twin'), 'id'))->toEqualCanonicalizing([$entries['faq-search-a'], $entries['faq-search-b']])
        ->and(array_column(faqSearchRows($admin, $operator, 'faq-category', 'q=twin'), 'id'))->toEqualCanonicalizing([$categories['faq-search-a'], $categories['faq-search-b']])
        ->and(array_column(faqSearchRows($admin, $operator, 'faq-entry', 'q=twin&scope=brand', [ConsoleSelection::SESSION_BRAND => $b->getKey()]), 'id'))->toBe([$entries['faq-search-b']])
        ->and(array_column(faqSearchRows($admin, $operator, 'faq-category', 'q=twin&scope=brand', [ConsoleSelection::SESSION_BRAND => $b->getKey()]), 'id'))->toBe([$categories['faq-search-b']]);
});

it('keeps its rows when an event is picked', function (): void {
    [$a, , $operator, $admin] = faqSearchWorld();
    $entry = faqSearchEntry($a, faqSearchCategory($a, 'Wide'), 'Wide question?');

    $rows = faqSearchRows($admin, $operator, 'faq-entry', 'q=wide&scope=event', [
        ConsoleSelection::SESSION_BRAND => $a->getKey(),
        ConsoleSelection::SESSION_EVENT => '01event',
    ]);

    expect(array_column($rows, 'id'))->toBe([$entry->getKey()]);
});

it('treats % and _ in the term as themselves', function (): void {
    [$a, , $operator, $admin] = faqSearchWorld();
    $category = faqSearchCategory($a, '100% Category');
    faqSearchCategory($a, '100 Category');
    faqSearchEntry($a, $category, '100% sure?');
    faqSearchEntry($a, $category, '100 sure?');
    faqSearchEntry($a, $category, 'Snake_question?');
    faqSearchEntry($a, $category, 'Snakexquestion?');

    expect(array_column(faqSearchRows($admin, $operator, 'faq-entry', 'q='.urlencode('0%')), 'title'))->toBe(['100% sure?'])
        ->and(array_column(faqSearchRows($admin, $operator, 'faq-entry', 'q='.urlencode('e_q')), 'title'))->toBe(['Snake_question?'])
        ->and(array_column(faqSearchRows($admin, $operator, 'faq-category', 'q='.urlencode('0%')), 'title'))->toBe(['100% Category']);
});

it('links to editor pages the person can open', function (): void {
    [$a, , $operator, $admin] = faqSearchWorld();
    faqSearchEntry($a, faqSearchCategory($a, 'Open category'), 'Open question?');

    foreach (['faq-entry', 'faq-category'] as $type) {
        $url = faqSearchRows($admin, $operator, $type, 'q=open')[0]['url'];
        $this->actingAs($admin)->get("http://{$operator->admin_host}{$url}")->assertOk();
    }
});

it('answers with the same number of queries for one hit and for many', function (): void {
    [$a, , $operator, $admin] = faqSearchWorld();
    $category = faqSearchCategory($a, 'Budget category 0');
    faqSearchEntry($a, $category, 'Budget question 0?');

    $count = function () use ($admin, $operator): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        test()->actingAs($admin)->postJson("http://{$operator->admin_host}/admin/search/results", ['q' => 'budget'])->assertOk();
        app()->forgetScopedInstances();

        return $queries;
    };

    $count();
    $few = $count();

    foreach (range(1, 5) as $n) {
        faqSearchEntry($a, faqSearchCategory($a, "Budget category {$n}"), "Budget question {$n}?");
    }

    expect(faqSearchRows($admin, $operator, 'faq-entry', 'q=budget'))->toHaveCount(6)
        ->and(faqSearchRows($admin, $operator, 'faq-category', 'q=budget'))->toHaveCount(6)
        ->and($count())->toBe($few);
});
