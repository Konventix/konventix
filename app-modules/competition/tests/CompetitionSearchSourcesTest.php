<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Competitions and disciplines in the console search (#677, D-SRC-06/09): each
 * read through the Query of its own list, so a hit is what that list shows to
 * a person with that capability, in the brands they reach.
 */
const COMPETITION_SEARCH_HOST = 'admin.tournaments.test';

/** @return array{0: Brand, 1: Brand} */
function competitionSearchBrands(): array
{
    return [
        Brand::factory()->create(['slug' => 'cmp-search-a', 'name' => 'Alpha']),
        Brand::factory()->create(['slug' => 'cmp-search-b', 'name' => 'Beta']),
    ];
}

/** @param  array<string, mixed>  $attributes */
function competitionSearchCompetition(Brand $brand, string $eventId, string $name, array $attributes = []): Competition
{
    app(BrandContext::class)->set($brand);

    return Competition::factory()->forEvent($eventId)->create(['name' => $name, ...$attributes]);
}

function competitionSearchDiscipline(Brand $brand, string $name, array $attributes = []): Discipline
{
    app(BrandContext::class)->set($brand);

    return Discipline::factory()->create(['name' => $name, ...$attributes]);
}

/** @return array<string, mixed> */
function competitionSearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson('http://'.COMPETITION_SEARCH_HOST.'/admin/search/results', searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    return $json;
}

/** @return list<array<string, mixed>> */
function competitionSearchRows(array $answer, string $type): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === $type) {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function competitionSearchTitles(array $answer, string $type): array
{
    return array_column(competitionSearchRows($answer, $type), 'title');
}

it('finds a competition by name or slug and shows its event, discipline and state', function (): void {
    [$a] = competitionSearchBrands();
    $eventId = competitionConsoleEvent($a, 'Summer LAN');
    [, $admin] = competitionOperator();
    $discipline = competitionSearchDiscipline($a, 'Rocket Cars');
    $cup = competitionSearchCompetition($a, $eventId, 'Grand Cup', [
        'slug' => 'grand-cup',
        'discipline_id' => $discipline->getKey(),
    ]);
    $cup->forceFill(['status' => CompetitionStatus::Published])->save();

    foreach (['grand', 'GRAND-CUP'] as $term) {
        expect(competitionSearchTitles(competitionSearchJson($admin, 'q='.urlencode($term)), 'competition'))->toBe(['Grand Cup']);
    }

    $row = competitionSearchRows(competitionSearchJson($admin, 'q=grand'), 'competition')[0];

    expect($row)->toMatchArray([
        'id' => $cup->getKey(),
        'type' => 'competition',
        'title' => 'Grand Cup',
        'subtitle' => 'Summer LAN · Rocket Cars',
        'badge' => 'published',
        'badgeState' => 'ok',
        'url' => '/admin/competitions/'.$cup->getKey().'/edit',
        'personal' => false,
    ])->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('finds a discipline by name or slug', function (): void {
    [$a] = competitionSearchBrands();
    [, $admin] = competitionOperator();
    $chess = competitionSearchDiscipline($a, 'Blitz Chess', ['slug' => 'blitz-chess']);

    foreach (['blitz', 'chess'] as $term) {
        $rows = competitionSearchRows(competitionSearchJson($admin, 'q='.$term), 'discipline');
        expect(array_column($rows, 'title'))->toBe(['Blitz Chess'])
            ->and($rows[0]['url'])->toBe('/admin/disciplines/'.$chess->getKey().'/edit');
    }
});

it('gives a person without the capability no group and no error', function (): void {
    [$a] = competitionSearchBrands();
    $eventId = competitionConsoleEvent($a);
    competitionSearchCompetition($a, $eventId, 'Hidden Cup');
    competitionSearchDiscipline($a, 'Hidden Game');

    [, $none] = competitionOperator(['platform.access-admin']);
    $answer = competitionSearchJson($none, 'q=hidden');
    expect($answer['groups'])->toBe([])->and($answer['incomplete'])->toBeFalse();

    // Viewing competitions does not open disciplines, and the other way round.
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    $answer = competitionSearchJson($viewer, 'q=hidden');
    expect(competitionSearchTitles($answer, 'competition'))->toBe(['Hidden Cup'])
        ->and(competitionSearchTitles($answer, 'discipline'))->toBe([]);

    [, $disciplines] = competitionOperator(['platform.access-admin', 'competition.manage-disciplines']);
    $answer = competitionSearchJson($disciplines, 'q=hidden');
    expect(competitionSearchTitles($answer, 'competition'))->toBe([])
        ->and(competitionSearchTitles($answer, 'discipline'))->toBe(['Hidden Game']);
});

it('stays inside the brands in reach, even for an identical name in another operator\'s brand', function (): void {
    [$a, $b] = competitionSearchBrands();
    $foreign = Brand::factory()->create(['slug' => 'cmp-search-foreign', 'operator_id' => Operator::factory()]);
    $eventA = competitionConsoleEvent($a);
    competitionSearchCompetition($a, $eventA, 'Twin Cup', ['slug' => 'twin-a']);
    competitionSearchCompetition($foreign, (string) Str::ulid(), 'Twin Cup', ['slug' => 'twin-f']);
    competitionSearchDiscipline($a, 'Twin Game', ['slug' => 'twin-game-a']);
    competitionSearchDiscipline($foreign, 'Twin Game', ['slug' => 'twin-game-f']);
    [, $admin] = competitionOperator();

    $answer = competitionSearchJson($admin, 'q=twin');

    expect(competitionSearchRows($answer, 'competition'))->toHaveCount(1)
        ->and(competitionSearchRows($answer, 'discipline'))->toHaveCount(1);

    // A brand-level person with the other brand picked sees nothing of brand A.
    $answer = competitionSearchJson($admin, 'q=twin&scope=brand', [ConsoleSelection::SESSION_BRAND => $b->getKey()]);
    expect($answer['groups'])->toBe([]);
});

it('narrows competitions to the picked event and leaves disciplines alone', function (): void {
    [$a] = competitionSearchBrands();
    $first = competitionConsoleEvent($a, 'First LAN');
    $second = competitionConsoleEvent($a, 'Second LAN');
    competitionSearchCompetition($a, $first, 'Cup One');
    competitionSearchCompetition($a, $second, 'Cup Two');
    competitionSearchDiscipline($a, 'Cup Game');
    [, $admin] = competitionOperator();

    $answer = competitionSearchJson($admin, 'q=cup&scope=event', [
        ConsoleSelection::SESSION_BRAND => $a->getKey(),
        ConsoleSelection::SESSION_EVENT => $second,
    ]);

    expect(competitionSearchTitles($answer, 'competition'))->toBe(['Cup Two'])
        ->and(competitionSearchTitles($answer, 'discipline'))->toBe(['Cup Game']);
});

it('treats % and _ in the term as themselves', function (): void {
    [$a] = competitionSearchBrands();
    $eventId = competitionConsoleEvent($a);
    competitionSearchCompetition($a, $eventId, '100% Cup', ['slug' => 'hundred']);
    competitionSearchCompetition($a, $eventId, '100 Cup', ['slug' => 'hundred-two']);
    competitionSearchDiscipline($a, 'Snake_game', ['slug' => 'snake-one']);
    competitionSearchDiscipline($a, 'Snakexgame', ['slug' => 'snake-two']);
    [, $admin] = competitionOperator();

    expect(competitionSearchTitles(competitionSearchJson($admin, 'q='.urlencode('0%')), 'competition'))->toBe(['100% Cup'])
        ->and(competitionSearchTitles(competitionSearchJson($admin, 'q='.urlencode('e_g')), 'discipline'))->toBe(['Snake_game']);
});

it('links to pages the person can open, a viewer to the competition and not further', function (): void {
    [$a] = competitionSearchBrands();
    $eventId = competitionConsoleEvent($a);
    competitionSearchCompetition($a, $eventId, 'Open Cup');
    competitionSearchDiscipline($a, 'Open Game');
    [, $admin] = competitionOperator();
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $answer = competitionSearchJson($admin, 'q=open');
    foreach (['competition', 'discipline'] as $type) {
        $this->actingAs($admin)->get('http://'.COMPETITION_SEARCH_HOST.competitionSearchRows($answer, $type)[0]['url'])->assertOk();
    }

    $url = competitionSearchRows(competitionSearchJson($viewer, 'q=open'), 'competition')[0]['url'];
    $this->actingAs($viewer)->get('http://'.COMPETITION_SEARCH_HOST.$url)->assertOk();
});

it('answers with the same number of queries for one hit and for many', function (): void {
    [$a] = competitionSearchBrands();
    $eventId = competitionConsoleEvent($a);
    [, $admin] = competitionOperator();
    $discipline = competitionSearchDiscipline($a, 'Budget Game');
    competitionSearchCompetition($a, $eventId, 'Budget Cup 0', ['discipline_id' => $discipline->getKey()]);
    competitionSearchDiscipline($a, 'Budget Game 0');

    $count = function () use ($admin): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        competitionSearchJson($admin, 'q=budget');

        return $queries;
    };

    // The first request warms the permission and event caches.
    $count();
    $few = $count();

    foreach (range(1, 5) as $n) {
        competitionSearchCompetition($a, $eventId, "Budget Cup {$n}", ['discipline_id' => competitionSearchDiscipline($a, "Budget Game {$n}")->getKey()]);
    }

    expect(competitionSearchRows(competitionSearchJson($admin, 'q=budget'), 'competition'))->toHaveCount(6)
        ->and($count())->toBe($few);
});

it('finds a competition by a word in its description or rules, with a plain excerpt', function (): void {
    [$a] = competitionSearchBrands();
    $eventId = competitionConsoleEvent($a, 'Summer LAN');
    [, $admin] = competitionOperator();
    competitionSearchCompetition($a, $eventId, 'Quake Cup', ['description' => 'A *friendly* bracket', 'rules' => 'No overtime. Bring your own Gamepad.']);

    $rows = competitionSearchRows(competitionSearchJson($admin, 'q=gamepad'), 'competition');

    expect(array_column($rows, 'title'))->toBe(['Quake Cup'])
        ->and($rows[0]['snippet'])->toBe('No overtime. Bring your own Gamepad.')
        ->and(competitionSearchTitles(competitionSearchJson($admin, 'q=friendly'), 'competition'))->toBe(['Quake Cup'])
        ->and(competitionSearchRows(competitionSearchJson($admin, 'q=friendly'), 'competition')[0]['snippet'])->toBe('A friendly bracket');
});
