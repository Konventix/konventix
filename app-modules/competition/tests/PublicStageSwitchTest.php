<?php

declare(strict_types=1);

use Konventix\Competition\Actions\CloseLeaderboardStage;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Pages\TournamentPages;

/**
 * The public page shows one stage at a time, the running one by default, for
 * every format with several stages (#652).
 */
function stageSwitchStages(): array
{
    [$competition] = competitionFieldWithRosters(4);

    $first = Stage::factory()->format('group_stage')->create(['competition_id' => $competition->getKey(), 'sequence' => 1]);
    $second = Stage::factory()->format('single_elimination')->create([
        'competition_id' => $competition->getKey(),
        'sequence' => 2,
        'entry_source' => StageEntrySource::PreviousStage,
    ]);

    return [$competition, $first, $second];
}

it('shows the first stage until a later one is drawn, then the latest started one', function (): void {
    $this->withBrand();

    [$competition, $first, $second] = stageSwitchStages();
    $pages = app(TournamentPages::class);

    expect($pages->stageOf($competition)?->id)->toBe($first->id);

    $first->forceFill(['generated_at' => now()])->save();

    expect($pages->stageOf($competition)?->id)->toBe($first->id);

    $second->forceFill(['generated_at' => now()])->save();

    expect($pages->stageOf($competition)?->id)->toBe($second->id);
});

it('shows the stage that is asked for and falls back for an id that is not the competition\'s', function (): void {
    $this->withBrand();

    [$competition, $first, $second] = stageSwitchStages();
    [, $foreign] = stageSwitchStages();
    $second->forceFill(['generated_at' => now()])->save();
    $pages = app(TournamentPages::class);

    expect($pages->stageOf($competition, $first->id)?->id)->toBe($first->id)
        ->and($pages->stageOf($competition, $foreign->id)?->id)->toBe($second->id)
        ->and($pages->stageOf($competition, 'nonsense')?->id)->toBe($second->id);
});

it('lists every stage in order and marks the running one and those not started', function (): void {
    $this->withBrand();

    [$competition, $first, $second] = stageSwitchStages();
    $first->forceFill(['generated_at' => now()])->save();

    $stages = app(TournamentPages::class)->publicStages($competition);

    expect(array_map(fn ($stage): string => $stage->id, $stages))->toBe([$first->id, $second->id])
        ->and(array_map(fn ($stage): bool => $stage->current, $stages))->toBe([true, false])
        ->and(array_map(fn ($stage): bool => $stage->started, $stages))->toBe([true, false]);
});

it('counts a leaderboard as started once the stage before it is done', function (): void {
    $this->withBrand();

    [$competition] = competitionFieldWithRosters(2);
    $competition->forceFill(['status' => CompetitionStatus::Running])->save();

    $first = Stage::factory()->leaderboard()->create(['competition_id' => $competition->getKey(), 'sequence' => 1]);
    $second = Stage::factory()->leaderboard()->create([
        'competition_id' => $competition->getKey(),
        'sequence' => 2,
        'entry_source' => StageEntrySource::PreviousStage,
    ]);
    $pages = app(TournamentPages::class);

    expect($pages->stageOf($competition)?->id)->toBe($first->id);

    app(CloseLeaderboardStage::class)->handle($first);

    expect($pages->stageOf($competition)?->id)->toBe($second->id);
});
