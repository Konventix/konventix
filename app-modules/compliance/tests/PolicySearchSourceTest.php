<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Models\Policy;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Policies in the console search (#677): the policy list's own Query, name and
 * slug. A policy with no brand is the operator's text every brand inherits, so
 * a brand-level person finds it too.
 */
function policySearchSetup(array $permissions = ['platform.access-admin', 'compliance.view-policies']): array
{
    [$operator, $admin] = eventsAdminOperator($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pol-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pol-search-b', 'name' => 'Beta']);

    return [$operator, $admin, $a, $b];
}

function policySearchIn(?Brand $brand, string $name, array $attributes = []): Policy
{
    app(BrandContext::class)->set($brand ?? Brand::query()->firstOrFail());

    return $brand === null
        ? Policy::factory()->operatorWide()->create(['name' => $name, ...$attributes])
        : Policy::factory()->create(['name' => $name, ...$attributes]);
}

/** @param array<string, mixed> $session */
function policySearchJson(object $user, string $query, array $session = []): array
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
function policySearchRows(array $answer): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === 'policy') {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function policySearchIds(array $answer): array
{
    return array_column(policySearchRows($answer), 'id');
}

it('finds a policy by name and slug, as the list shows it, linking to the editor', function (): void {
    [, $admin, $a] = policySearchSetup();
    $policy = policySearchIn($a, 'Terms of Participation', ['slug' => 'terms-of-participation']);

    $byName = policySearchJson($admin, 'q=participation');
    $bySlug = policySearchJson($admin, 'q=terms-of');
    $row = policySearchRows($byName)[0];

    expect(policySearchIds($byName))->toBe([$policy->getKey()])
        ->and(policySearchIds($bySlug))->toBe([$policy->getKey()])
        ->and($byName['groups'][0]['label'])->toBe('Policies')
        ->and($row)->toMatchArray([
            'url' => '/admin/policies/'.$policy->getKey().'/edit',
            'subtitle' => 'terms-of-participation · Alpha',
            'personal' => false,
        ]);

    test()->actingAs($admin)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
});

it('offers no group to a person without the capability', function (): void {
    [, $admin, $a] = policySearchSetup(['platform.access-admin']);
    policySearchIn($a, 'Hidden Policy');

    expect(policySearchJson($admin, 'q=hidden')['groups'])->toBe([]);
});

it('shows a brand-level person their brand\'s policies and the operator-wide ones, never a sibling\'s', function (): void {
    [, $admin, $a, $b] = policySearchSetup();
    $mine = brandConsoleUser($a, ['platform.access-admin', 'compliance.view-policies']);
    $onA = policySearchIn($a, 'Shared Rules A');
    $onB = policySearchIn($b, 'Shared Rules B');
    $wide = policySearchIn(null, 'Shared Rules Operator');

    $own = policySearchJson($mine, 'q=shared+rules');
    $all = policySearchJson($admin, 'q=shared+rules');

    expect(policySearchIds($own))->toEqualCanonicalizing([$onA->getKey(), $wide->getKey()])
        ->and(policySearchIds($all))->toEqualCanonicalizing([$onA->getKey(), $onB->getKey(), $wide->getKey()]);

    $wideRow = collect(policySearchRows($own))->firstWhere('id', $wide->getKey());
    expect($wideRow['subtitle'])->toEndWith('Operator-wide');

    // The operator-wide row opens for the brand-level person, as on the list.
    test()->actingAs($mine)->get('http://admin.eventsadmin.test'.$wideRow['url'])->assertOk();
});

it('keeps the operator-wide policies when the search is narrowed to a picked brand', function (): void {
    [, $admin, $a, $b] = policySearchSetup();
    $onA = policySearchIn($a, 'Pick Rules A');
    policySearchIn($b, 'Pick Rules B');
    $wide = policySearchIn(null, 'Pick Rules Operator');

    $picked = policySearchJson($admin, 'q=pick+rules&scope=brand', [ConsoleSelection::SESSION_BRAND => $a->getKey()]);

    expect(policySearchIds($picked))->toEqualCanonicalizing([$onA->getKey(), $wide->getKey()]);
});

it('stays inside the brand with another brand\'s identically named policy', function (): void {
    [, , $a, $b] = policySearchSetup();
    $mine = brandConsoleUser($a, ['platform.access-admin', 'compliance.view-policies']);
    $onA = policySearchIn($a, 'Privacy Notice', ['slug' => 'privacy']);
    policySearchIn($b, 'Privacy Notice', ['slug' => 'privacy']);

    expect(policySearchIds(policySearchJson($mine, 'q=privacy+notice')))->toBe([$onA->getKey()]);
});

it('treats % and _ in the term as themselves', function (): void {
    [, $admin, $a] = policySearchSetup();
    $percent = policySearchIn($a, '100% Fair Play', ['slug' => 'pct']);
    policySearchIn($a, '100 Fair Play', ['slug' => 'nopct']);
    $under = policySearchIn($a, 'House', ['slug' => 'house_rules']);
    policySearchIn($a, 'Houses', ['slug' => 'housexrules']);

    expect(policySearchIds(policySearchJson($admin, 'q='.urlencode('100%'))))->toBe([$percent->getKey()])
        ->and(policySearchIds(policySearchJson($admin, 'q='.urlencode('e_r'))))->toBe([$under->getKey()]);
});

it('asks the database the same number of questions for one hit and for many', function (): void {
    [, $admin, $a] = policySearchSetup();
    $count = function () use ($admin): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        policySearchJson($admin, 'q=budget');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    policySearchIn($a, 'Budget 1');
    $count();
    $one = $count();
    foreach (range(2, 9) as $n) {
        policySearchIn($a, "Budget {$n}");
    }

    expect($count())->toBe($one);
});
