<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Konventix\Competition\Actions\StartMatch;
use Konventix\Competition\Board\Events\MatchStarted;
use Konventix\Competition\Desk\TournamentDesk;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * #816 (SX31): "Start" on a game-server match without a time left it live with
 * no server, because GameOps provisions only a match it was told about and
 * only a timed match is announced. Such a start now times the match for the
 * moment of the click and announces it; GameOps sets it live once its server
 * is configured. Hand-played games and timed matches start as before.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-21 13:00:00', 'UTC'));
    $this->brand = $this->withBrand();
    [$this->competition] = competitionFieldWithRosters(4);
    $this->stage = competitionGeneratedStage($this->competition);
    $this->competition->forceFill(['status' => CompetitionStatus::Running])->save();
    $this->match = competitionMatchAt($this->stage, 1, 1);
    $this->activateModule('game-ops', $this->brand);
});

function startUntimedOnAGameServer(Competition $competition, string $engine): void
{
    $gameId = pickerTestAnnounce((string) $competition->brand_id, engine: $engine);
    Discipline::withoutBrandScope()->whereKey($competition->discipline_id)->update(['game_id' => $gameId, 'game_mode' => 'competitive']);
}

it('times and announces an untimed game-server match instead of starting it', function (): void {
    startUntimedOnAGameServer($this->competition, 'cs2');
    Event::fake([MatchScheduled::class, MatchStarted::class]);

    $result = app(StartMatch::class)->handle($this->match);

    expect($result->state)->toBe(MatchState::Scheduled)
        ->and($result->scheduled_at?->toIso8601String())->toBe('2026-11-21T13:00:00+00:00')
        ->and($result->started_at)->toBeNull()
        ->and($result->announced_at)->not->toBeNull();
    Event::assertDispatched(MatchScheduled::class, fn (MatchScheduled $event): bool => $event->matchId === (string) $this->match->getKey()
        && $event->gameId !== null);
    Event::assertNotDispatched(MatchStarted::class);
});

it('starts a timed game-server match as before', function (): void {
    startUntimedOnAGameServer($this->competition, 'cs2');
    $this->match->forceFill(['state' => MatchState::Scheduled, 'scheduled_at' => now()])->save();
    Event::fake([MatchStarted::class]);

    expect(app(StartMatch::class)->handle($this->match->refresh())->state)->toBe(MatchState::Live);
    Event::assertDispatched(MatchStarted::class);
});

it('starts an untimed game-server match as before where GameOps is off for the brand', function (): void {
    startUntimedOnAGameServer($this->competition, 'cs2');
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));
    Event::fake([MatchScheduled::class, MatchStarted::class]);

    expect(app(StartMatch::class)->handle($this->match)->state)->toBe(MatchState::Live);
    Event::assertDispatched(MatchStarted::class);
});

it('tells the desk which matches a server starts, so it offers "time it now" for them', function (): void {
    $deskMatch = fn (): mixed => collect(app(TournamentDesk::class)->for($this->competition->fresh())->matches)
        ->firstWhere('id', $this->match->id);

    expect($deskMatch()?->runsOnServer)->toBeFalse();

    startUntimedOnAGameServer($this->competition, 'cs2');

    expect($deskMatch()?->runsOnServer)->toBeTrue();
});

it('starts an untimed match of a hand-played game as before', function (): void {
    startUntimedOnAGameServer($this->competition, 'manual');
    Event::fake([MatchScheduled::class, MatchStarted::class]);

    expect(app(StartMatch::class)->handle($this->match)->state)->toBe(MatchState::Live);
    Event::assertDispatched(MatchStarted::class);
    Event::assertNotDispatched(MatchScheduled::class);
});
