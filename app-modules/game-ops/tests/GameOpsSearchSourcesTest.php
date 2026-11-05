<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Event\Models\Event;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Laravel\Pennant\Feature;

/**
 * Games, catalogue servers and game sessions in the console search (#677):
 * the three lists' own Queries. Sessions are found by team name, not by the
 * snapshot's text, which also holds JSON keys and member ids.
 */
function gameOpsSearchSetup(array $permissions = ['platform.access-admin', 'game-ops.manage-catalogue', 'game-ops.manage-servers', 'game-ops.view-sessions']): array
{
    [$operator, $admin] = eventsAdminOperator($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'go-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'go-search-b', 'name' => 'Beta']);

    foreach ([$a, $b] as $brand) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName('game-ops'));
    }

    return [$operator, $admin, $a, $b];
}

function gameOpsSearchGame(Brand $brand, string $name, array $attributes = []): Game
{
    app(BrandContext::class)->set($brand);

    return Game::factory()->create(['name' => $name, ...$attributes]);
}

function gameOpsSearchServer(Brand $brand, string $name, array $attributes = []): StaticServer
{
    app(BrandContext::class)->set($brand);

    return StaticServer::factory()->create(['name' => $name, ...$attributes]);
}

function gameOpsSearchSession(Brand $brand, Game $game, string $sideA, string $sideB, array $attributes = []): MatchSession
{
    app(BrandContext::class)->set($brand);

    return gameOpsNamedSession($game, $sideA, $sideB, $attributes);
}

/** @param array<string, mixed> $session */
function gameOpsSearchJson(object $user, string $query, array $session = []): array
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
function gameOpsSearchRows(array $answer, string $type): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === $type) {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function gameOpsSearchIds(array $answer, string $type): array
{
    return array_column(gameOpsSearchRows($answer, $type), 'id');
}

it('finds a game by name and slug and links to its edit page', function (): void {
    [, $admin, $a] = gameOpsSearchSetup();
    $game = gameOpsSearchGame($a, 'Counter-Strike 2', ['slug' => 'cs2-main']);

    $byName = gameOpsSearchJson($admin, 'q=counter-strike');
    $bySlug = gameOpsSearchJson($admin, 'q=cs2-ma');
    $row = gameOpsSearchRows($byName, 'game')[0];

    expect(gameOpsSearchIds($byName, 'game'))->toBe([$game->getKey()])
        ->and(gameOpsSearchIds($bySlug, 'game'))->toBe([$game->getKey()])
        ->and($row)->toMatchArray([
            'title' => 'Counter-Strike 2',
            'url' => '/admin/game-ops/games/'.$game->getKey().'/edit',
            'subtitle' => 'cs2-main · cs2 · 0 modes · Alpha',
            'personal' => false,
        ]);

    test()->actingAs($admin)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
});

it('finds a catalogue server by name and host without a secret, linking to the filtered list', function (): void {
    [, $admin, $a] = gameOpsSearchSetup();
    $server = gameOpsSearchServer($a, 'Hall Server 1', ['host' => 'cs1.lan.example']);

    $byName = gameOpsSearchJson($admin, 'q=hall+server');
    $byHost = gameOpsSearchJson($admin, 'q=cs1.lan');
    $row = gameOpsSearchRows($byName, 'game-server')[0];

    expect(gameOpsSearchIds($byName, 'game-server'))->toBe([$server->getKey()])
        ->and(gameOpsSearchIds($byHost, 'game-server'))->toBe([$server->getKey()])
        ->and($row)->toMatchArray([
            'url' => '/admin/game-ops/servers?search=Hall%20Server%201&brand='.$a->getKey(),
            'subtitle' => 'cs1.lan.example:27015 · Alpha',
            'personal' => false,
        ])
        ->and(json_encode($byName))->not->toContain('static-rcon-secret')
        ->and(json_encode($byName))->not->toContain('static-join-secret');

    test()->actingAs($admin)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
});

it('finds a session by team name and shows the list\'s title, game and state, without member ids', function (): void {
    [, $admin, $a] = gameOpsSearchSetup();
    $game = gameOpsSearchGame($a, 'Counter-Strike 2');
    $session = gameOpsSearchSession($a, $game, 'Team Rocket', 'Team Aqua');

    $answer = gameOpsSearchJson($admin, 'q=rocket');
    $row = gameOpsSearchRows($answer, 'game-session')[0];

    expect(gameOpsSearchIds($answer, 'game-session'))->toBe([$session->getKey()])
        ->and(gameOpsSearchIds(gameOpsSearchJson($admin, 'q=aqua'), 'game-session'))->toBe([$session->getKey()])
        ->and($row)->toMatchArray([
            'title' => 'Team Rocket vs Team Aqua',
            'url' => '/admin/game-ops/sessions/'.$session->getKey(),
            'badge' => 'Waiting',
            'personal' => false,
        ])
        ->and($row['subtitle'])->toStartWith('Counter-Strike 2')
        ->and(json_encode($row))->not->toContain('entrant')
        ->and(json_encode($row))->not->toContain('member');

    test()->actingAs($admin)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
});

it('does not hit every session for a JSON key, a member id or the word "members"', function (): void {
    [, $admin, $a] = gameOpsSearchSetup();
    $game = gameOpsSearchGame($a, 'Counter-Strike 2');
    $memberId = (string) Str::ulid();
    gameOpsSearchSession($a, $game, 'Team Rocket', 'Team Aqua');
    gameOpsSearchSession($a, $game, 'Team Magma', 'Team Galactic');
    MatchSession::query()->each(fn (MatchSession $session) => $session->forceFill(['sides' => array_map(
        fn (array $side): array => [...$side, 'member_user_ids' => [$memberId]],
        $session->sides,
    )])->save());

    foreach (['members', 'member_user_ids', 'entrant_id', 'name', 'entrant', $memberId] as $term) {
        expect(gameOpsSearchIds(gameOpsSearchJson($admin, 'q='.urlencode($term)), 'game-session'))->toBe([], "term {$term}");
    }

    // A team whose name contains such a word is still found by it.
    gameOpsSearchSession($a, $game, 'The Members', 'Team Other');
    expect(gameOpsSearchRows(gameOpsSearchJson($admin, 'q=members'), 'game-session'))->toHaveCount(1);
});

it('finds a session by its own id', function (): void {
    [, $admin, $a] = gameOpsSearchSetup();
    $session = gameOpsSearchSession($a, gameOpsSearchGame($a, 'Counter-Strike 2'), 'Team Rocket', 'Team Aqua');
    gameOpsSearchSession($a, Game::query()->firstOrFail(), 'Team Magma', 'Team Galactic');

    $answer = gameOpsSearchJson($admin, 'q='.$session->getKey());

    expect(gameOpsSearchIds($answer, 'game-session'))->toBe([$session->getKey()])
        ->and(gameOpsSearchRows($answer, 'game-session')[0]['exact'])->toBeTrue();
});

it('marks a failed session as needing the desk', function (): void {
    [, $admin, $a] = gameOpsSearchSetup();
    gameOpsSearchSession($a, gameOpsSearchGame($a, 'Counter-Strike 2'), 'Team Rocket', 'Team Aqua', ['state' => MatchSessionState::Failed]);

    $row = gameOpsSearchRows(gameOpsSearchJson($admin, 'q=rocket'), 'game-session')[0];

    expect($row['badge'])->toBe('Needs the desk')
        ->and($row['badgeState'])->toBe('danger');
});

it('offers each group only with its own capability, and no error without any', function (): void {
    [, , $a] = gameOpsSearchSetup();
    $game = gameOpsSearchGame($a, 'Gated Game');
    gameOpsSearchServer($a, 'Gated Server');
    gameOpsSearchSession($a, $game, 'Gated Team', 'Other Team');

    $none = brandConsoleUser($a, ['platform.access-admin']);
    $catalogue = brandConsoleUser($a, ['platform.access-admin', 'game-ops.manage-catalogue']);
    $servers = brandConsoleUser($a, ['platform.access-admin', 'game-ops.manage-servers']);
    $sessions = brandConsoleUser($a, ['platform.access-admin', 'game-ops.view-sessions']);

    $types = fn (object $user): array => array_column(gameOpsSearchJson($user, 'q=gated')['groups'], 'type');

    expect($types($none))->toBe([])
        ->and($types($catalogue))->toBe(['game'])
        ->and($types($servers))->toBe(['game-server'])
        ->and($types($sessions))->toBe(['game-session']);
});

it('stays inside the brands of the person, including another brand\'s identical names', function (): void {
    [, $admin, $a, $b] = gameOpsSearchSetup();
    $mine = brandConsoleUser($a, ['platform.access-admin', 'game-ops.manage-catalogue', 'game-ops.manage-servers', 'game-ops.view-sessions']);
    $gameA = gameOpsSearchGame($a, 'Twin Game');
    $gameB = gameOpsSearchGame($b, 'Twin Game');
    $serverA = gameOpsSearchServer($a, 'Twin Server');
    $serverB = gameOpsSearchServer($b, 'Twin Server');
    $sessionA = gameOpsSearchSession($a, $gameA, 'Twin Team', 'Rival A');
    $sessionB = gameOpsSearchSession($b, $gameB, 'Twin Team', 'Rival B');

    $own = gameOpsSearchJson($mine, 'q=twin');
    $all = gameOpsSearchJson($admin, 'q=twin');
    $picked = gameOpsSearchJson($admin, 'q=twin&scope=brand', [ConsoleSelection::SESSION_BRAND => $b->getKey()]);

    expect(gameOpsSearchIds($own, 'game'))->toBe([$gameA->getKey()])
        ->and(gameOpsSearchIds($own, 'game-server'))->toBe([$serverA->getKey()])
        ->and(gameOpsSearchIds($own, 'game-session'))->toBe([$sessionA->getKey()])
        ->and(gameOpsSearchIds($all, 'game-session'))->toEqualCanonicalizing([$sessionA->getKey(), $sessionB->getKey()])
        ->and(gameOpsSearchIds($picked, 'game'))->toBe([$gameB->getKey()])
        ->and(gameOpsSearchIds($picked, 'game-server'))->toBe([$serverB->getKey()])
        ->and(gameOpsSearchIds($picked, 'game-session'))->toBe([$sessionB->getKey()]);
});

it('treats % and _ in the term as themselves', function (): void {
    [, $admin, $a] = gameOpsSearchSetup();
    $game = gameOpsSearchGame($a, '100% Game', ['slug' => 'pct']);
    gameOpsSearchGame($a, '100 Game', ['slug' => 'nopct']);
    $server = gameOpsSearchServer($a, 'Snake_case Server', ['host' => 'snake.example']);
    gameOpsSearchServer($a, 'Snakexcase Server', ['host' => 'snakex.example']);
    $session = gameOpsSearchSession($a, $game, 'Team_One', 'Team Two');
    gameOpsSearchSession($a, $game, 'TeamxOne', 'Team Three');

    expect(gameOpsSearchIds(gameOpsSearchJson($admin, 'q='.urlencode('100%')), 'game'))->toBe([$game->getKey()])
        ->and(gameOpsSearchIds(gameOpsSearchJson($admin, 'q='.urlencode('e_c')), 'game-server'))->toBe([$server->getKey()])
        ->and(gameOpsSearchIds(gameOpsSearchJson($admin, 'q='.urlencode('m_O')), 'game-session'))->toBe([$session->getKey()])
        ->and(gameOpsSearchIds(gameOpsSearchJson($admin, 'q='.urlencode('0%')), 'game-session'))->toBe([]);
});

it('narrows sessions to the picked event and leaves games and servers unchanged', function (): void {
    [, $admin, $a] = gameOpsSearchSetup();
    app(BrandContext::class)->set($a);
    $event = Event::factory()->create();
    $game = gameOpsSearchGame($a, 'Pick Game');
    gameOpsSearchServer($a, 'Pick Server');
    $inEvent = gameOpsSearchSession($a, $game, 'Pick One', 'Rival', ['event_id' => $event->getKey()]);
    gameOpsSearchSession($a, $game, 'Pick Two', 'Rival');

    $answer = gameOpsSearchJson($admin, 'q=pick&scope=event', [ConsoleSelection::SESSION_BRAND => $a->getKey(), ConsoleSelection::SESSION_EVENT => $event->getKey()]);

    expect(gameOpsSearchIds($answer, 'game-session'))->toBe([$inEvent->getKey()])
        ->and(gameOpsSearchIds($answer, 'game'))->toBe([$game->getKey()])
        ->and(gameOpsSearchRows($answer, 'game-server'))->toHaveCount(1);
});

it('asks the database the same number of questions for one hit and for many', function (): void {
    [, $admin, $a] = gameOpsSearchSetup();
    $game = gameOpsSearchGame($a, 'Budget Game 1');
    $count = function () use ($admin): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        gameOpsSearchJson($admin, 'q=budget');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    gameOpsSearchServer($a, 'Budget Server 1');
    gameOpsSearchSession($a, $game, 'Budget Team 1', 'Rival');
    $count();
    $one = $count();
    foreach (range(2, 9) as $n) {
        $other = gameOpsSearchGame($a, "Budget Game {$n}");
        gameOpsSearchServer($a, "Budget Server {$n}", ['game_id' => $other->getKey()]);
        gameOpsSearchSession($a, $other, "Budget Team {$n}", 'Rival');
    }

    expect($count())->toBe($one);
});
