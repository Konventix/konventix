<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Sponsoring\Models\Sponsor;
use Laravel\Pennant\Feature;

/**
 * Sponsors in the console search (#677, D-SRC-09): the name, read through the
 * `SponsorsQuery` behind the sponsor list and its edit page.
 */

/** @return array{0: Brand, 1: Brand, 2: Operator, 3: object} */
function sponsorSearchWorld(?array $permissions = null): array
{
    $a = Brand::factory()->create(['slug' => 'spn-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['slug' => 'spn-search-b', 'name' => 'Beta', 'operator_id' => $a->operator_id]);

    foreach ([$a, $b] as $brand) {
        test()->activateModule('sponsoring', $brand);
    }

    [$operator, $admin] = sponsoringConsoleOperator($a, $permissions);

    return [$a, $b, $operator, $admin];
}

/** @param  array<string, mixed>  $attributes */
function sponsorSearchSponsor(Brand $brand, string $name, array $attributes = []): Sponsor
{
    app(BrandContext::class)->set($brand);

    return Sponsor::factory()->create(['name' => $name, ...$attributes]);
}

/** @return list<array<string, mixed>> */
function sponsorSearchRows(object $user, Operator $operator, string $query, array $session = []): array
{
    $answer = test()->actingAs($user)->withSession($session)
        ->postJson("http://{$operator->admin_host}/admin/search/results", searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    foreach ($answer['groups'] as $group) {
        if ($group['type'] === 'sponsor') {
            return $group['results'];
        }
    }

    expect($answer['incomplete'])->toBeFalse();

    return [];
}

it('finds a sponsor by name and shows what the list shows', function (): void {
    [$a, , $operator, $admin] = sponsorSearchWorld();
    $sponsor = sponsorSearchSponsor($a, 'Hexatech Systems', ['url' => 'https://hexatech.example']);
    sponsorSearchSponsor($a, 'Dormant GmbH', ['active' => false]);

    expect(sponsorSearchRows($admin, $operator, 'q=hexa')[0])->toMatchArray([
        'id' => $sponsor->getKey(),
        'type' => 'sponsor',
        'title' => 'Hexatech Systems',
        'subtitle' => 'https://hexatech.example · Alpha',
        'badge' => 'Active',
        'badgeState' => 'ok',
        'url' => '/admin/sponsors/'.$sponsor->getKey().'/edit',
        'personal' => false,
    ]);

    $dormant = sponsorSearchRows($admin, $operator, 'q=dormant');
    expect($dormant[0]['badge'])->toBe('Inactive')
        ->and($dormant[0]['badgeState'])->toBeNull()
        ->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('gives a person without the capability no group and no error', function (): void {
    [$a, , $operator, $admin] = sponsorSearchWorld(['platform.access-admin']);
    sponsorSearchSponsor($a, 'Hidden Sponsor');

    expect(sponsorSearchRows($admin, $operator, 'q=hidden'))->toBe([]);
});

it('stays inside the brands in reach and the picked brand, even for an identical name', function (): void {
    [$a, $b, $operator, $admin] = sponsorSearchWorld();
    $foreign = Brand::factory()->create(['slug' => 'spn-search-foreign', 'operator_id' => Operator::factory()]);
    $this->activateModule('sponsoring', $foreign);
    $forA = sponsorSearchSponsor($a, 'Twin Corp');
    $forB = sponsorSearchSponsor($b, 'Twin Corp');
    sponsorSearchSponsor($foreign, 'Twin Corp');

    expect(array_column(sponsorSearchRows($admin, $operator, 'q=twin'), 'id'))->toEqualCanonicalizing([$forA->getKey(), $forB->getKey()])
        ->and(array_column(sponsorSearchRows($admin, $operator, 'q=twin&scope=brand', [ConsoleSelection::SESSION_BRAND => $a->getKey()]), 'id'))->toBe([$forA->getKey()]);
});

it('skips a brand with Sponsoring switched off and keeps its rows when an event is picked', function (): void {
    [$a, $b, $operator, $admin] = sponsorSearchWorld();
    $forA = sponsorSearchSponsor($a, 'Gated Corp');
    sponsorSearchSponsor($b, 'Gated Corp');
    Feature::for($b)->deactivate(app(ModuleGate::class)->featureName('sponsoring'));

    expect(array_column(sponsorSearchRows($admin, $operator, 'q=gated'), 'id'))->toBe([$forA->getKey()])
        ->and(array_column(sponsorSearchRows($admin, $operator, 'q=gated&scope=event', [
            ConsoleSelection::SESSION_BRAND => $a->getKey(),
            ConsoleSelection::SESSION_EVENT => '01event',
        ]), 'id'))->toBe([$forA->getKey()]);
});

it('treats % and _ in the term as themselves', function (): void {
    [$a, , $operator, $admin] = sponsorSearchWorld();
    sponsorSearchSponsor($a, '100% Bank');
    sponsorSearchSponsor($a, '100 Bank');
    sponsorSearchSponsor($a, 'Snake_works');
    sponsorSearchSponsor($a, 'Snakexworks');

    expect(array_column(sponsorSearchRows($admin, $operator, 'q='.urlencode('0%')), 'title'))->toBe(['100% Bank'])
        ->and(array_column(sponsorSearchRows($admin, $operator, 'q='.urlencode('e_w')), 'title'))->toBe(['Snake_works']);
});

it('links to an edit page the person can open', function (): void {
    [$a, , $operator, $admin] = sponsorSearchWorld();
    sponsorSearchSponsor($a, 'Open Corp');

    $url = sponsorSearchRows($admin, $operator, 'q=open')[0]['url'];

    $this->actingAs($admin)->get("http://{$operator->admin_host}{$url}")->assertOk();
});

it('answers with the same number of queries for one hit and for many', function (): void {
    [$a, , $operator, $admin] = sponsorSearchWorld();
    sponsorSearchSponsor($a, 'Budget Corp 0');

    $count = function () use ($admin, $operator): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        sponsorSearchRows($admin, $operator, 'q=budget');

        return $queries;
    };

    $count();
    $few = $count();

    foreach (range(1, 5) as $n) {
        sponsorSearchSponsor($a, "Budget Corp {$n}");
    }

    expect(sponsorSearchRows($admin, $operator, 'q=budget'))->toHaveCount(6)
        ->and($count())->toBe($few);
});
