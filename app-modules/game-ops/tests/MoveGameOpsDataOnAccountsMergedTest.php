<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * #285 (spec B8): game accounts and session roster snapshots follow the
 * person. A roster that already lists the survivor lists them once.
 */
beforeEach(function (): void {
    $this->withBrand();
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
});

function gameOpsMergeSession(object $test, array $alpha, array $bravo): MatchSession
{
    return MatchSession::factory()->create([
        'game_id' => $test->game->id,
        'game_mode_id' => $test->mode->id,
        'scheduled_at' => now()->addHours(2),
        'sides' => [
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Alpha', 'member_user_ids' => $alpha],
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Bravo', 'member_user_ids' => $bravo],
        ],
    ]);
}

it('moves the game account and replaces the person in every roster', function (): void {
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $mate = (string) Str::ulid();
    gameOpsLinkSteam($closed, '76561198000000777');
    $session = gameOpsMergeSession($this, [$closed, $mate], [(string) Str::ulid()]);
    $both = gameOpsMergeSession($this, [$survivor, $closed], [(string) Str::ulid()]);

    // A second brand's session: the merge runs where BrandScope reads nothing.
    $other = Brand::factory()->create();
    $otherSession = MatchSession::factory()->create([
        'brand_id' => $other->getKey(),
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
        'scheduled_at' => now()->addHours(3),
        'sides' => [
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Alpha', 'member_user_ids' => [(string) Str::ulid()]],
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Bravo', 'member_user_ids' => [$mate, $closed]],
        ],
    ]);

    $report = identityMergeDispatch($survivor, $closed);

    expect(PlayerGameAccount::query()->where('user_id', $survivor)->value('provider_user_id'))->toBe('76561198000000777')
        ->and($session->refresh()->sides[0]['member_user_ids'])->toBe([$survivor, $mate])
        ->and($both->refresh()->sides[0]['member_user_ids'])->toBe([$survivor])
        ->and(MatchSession::withoutBrandScope()->findOrFail($otherSession->getKey())->sides[1]['member_user_ids'])->toBe([$mate, $survivor])
        ->and(identityMergeLines($report, 'game-ops'))->toBe([
            ['module' => 'game-ops', 'what' => 'Game accounts', 'count' => 1],
            ['module' => 'game-ops', 'what' => 'Match rosters', 'count' => 3],
        ]);
});

it('keeps the survivor game account for the same platform', function (): void {
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    gameOpsLinkSteam($survivor, '76561198000000778');
    gameOpsLinkSteam($closed, '76561198000000779');

    $report = identityMergeDispatch($survivor, $closed);

    expect(PlayerGameAccount::query()->where('user_id', $closed)->exists())->toBeFalse()
        ->and(PlayerGameAccount::query()->where('user_id', $survivor)->value('provider_user_id'))->toBe('76561198000000778')
        ->and(identityMergeLines($report, 'game-ops', 'conflicts'))->toBe([[
            'module' => 'game-ops',
            'what' => 'Game account for the same platform',
            'resolution' => "Kept the surviving account's entry; the closed account's duplicate was removed.",
        ]]);
});

it('previews a merge without touching game accounts or rosters', function (): void {
    $survivor = User::factory()->create(['email' => 'kept@gamesmerge.test']);
    $closed = User::factory()->create(['email' => 'closed@gamesmerge.test']);
    $admin = User::factory()->create();
    gameOpsLinkSteam((string) $closed->getKey(), '76561198000000780');
    $session = gameOpsMergeSession($this, [(string) $closed->getKey()], [(string) Str::ulid()]);

    $report = app(MergeUserAccounts::class)->preview($survivor, 'closed@gamesmerge.test', $admin);

    expect(array_column(identityMergeLines($report, 'game-ops'), 'what'))->toBe(['Game accounts', 'Match rosters'])
        ->and(PlayerGameAccount::query()->where('user_id', (string) $closed->getKey())->exists())->toBeTrue()
        ->and($session->refresh()->sides[0]['member_user_ids'])->toBe([(string) $closed->getKey()]);
});

it('changes nothing when the merge is delivered again', function (): void {
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    gameOpsMergeSession($this, [$closed], [(string) Str::ulid()]);

    identityMergeDispatch($survivor, $closed);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('leaves a malformed side of a roster snapshot alone instead of aborting the merge (#432)', function (): void {
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $session = MatchSession::factory()->create([
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
        'scheduled_at' => now()->addHours(2),
        'sides' => [
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Alpha', 'member_user_ids' => [$closed]],
            ['entrant_id' => (string) Str::ulid(), 'name' => $closed],
        ],
    ]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($session->refresh()->sides[0]['member_user_ids'])->toBe([$survivor])
        ->and($session->sides[1])->not->toHaveKey('member_user_ids')
        ->and(collect(identityMergeLines($report, 'game-ops'))->pluck('count', 'what')->all())->toBe(['Match rosters' => 1])
        ->and(collect(identityMergeLines($report, 'game-ops', 'conflicts'))->pluck('what')->all())->toBe(['Match roster with a malformed side']);
});
