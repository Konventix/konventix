<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\AdvanceBracket;
use Konventix\Competition\Actions\AnnounceSignupOpened;
use Konventix\Competition\Actions\CalculateStandings;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Actions\EscalateServerResults;
use Konventix\Competition\Actions\FileServerResult;
use Konventix\Competition\Actions\ForfeitRetiredEntrants;
use Konventix\Competition\Actions\RecordMatchHistory;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Actions\SyncEntrantCompleteness;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0015 step 4 (addendum R21, R22, §6): the services that are no
 * operations have left `src/Actions`; the inner Actions admit only a named
 * system actor; every listener and command that reaches one runs under its
 * own name, with nobody signed in.
 */
dataset('competition system-only actions', [
    'history' => RecordMatchHistory::class,
    'advance' => AdvanceBracket::class,
    'standings' => CalculateStandings::class,
    'stage plan' => EnsureStagePlan::class,
    'completeness' => SyncEntrantCompleteness::class,
    'forfeits' => ForfeitRetiredEntrants::class,
    'signup opened' => AnnounceSignupOpened::class,
    'escalation' => EscalateServerResults::class,
    'server result' => FileServerResult::class,
]);

it('refuses a signed-in person every system-only action, audited and logged', function (string $action): void {
    $this->withBrand();

    competitionAssertDenied($action);
})->with('competition system-only actions');

it('lets a named system actor run a system-only action', function (): void {
    $this->withBrand();
    $stage = Stage::factory()->create();
    StagePlan::withoutBrandScope()->where('stage_id', $stage->id)->delete();

    $plan = app(ActionDispatcher::class)->as(Actor::system('competition:test'))->dispatch(EnsureStagePlan::class, $stage);

    expect($plan)->toBeInstanceOf(StagePlan::class)
        ->and(StagePlan::withoutBrandScope()->where('stage_id', $stage->id)->count())->toBe(1);
});

it('moved the services out of src/Actions', function (): void {
    foreach (['AnnounceProjectedEnd', 'ProjectEligibleRegistration', 'ForgetPerson', 'DeletePersonsProofs'] as $name) {
        expect(class_exists('Konventix\\Competition\\Actions\\'.$name))->toBeFalse($name);
    }

    expect(class_exists('Konventix\\Competition\\Board\\AnnounceProjectedEnd'))->toBeTrue()
        ->and(class_exists('Konventix\\Competition\\Projections\\ProjectEligibleRegistration'))->toBeTrue()
        ->and(class_exists('Konventix\\Competition\\Gdpr\\ForgetPerson'))->toBeTrue()
        ->and(class_exists('Konventix\\Competition\\Gdpr\\DeletePersonsProofs'))->toBeTrue()
        ->and(method_exists(FileServerResult::class, 'wasFiledBefore'))->toBeFalse()
        ->and(method_exists(FileServerResult::class, 'playThroughStart'))->toBeFalse();
});

it('refuses RecordMatchResult to a person without record-results', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(2, ['status' => CompetitionStatus::Running]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);

    competitionAssertDenied(RecordMatchResult::class, $match, [], null);

    expect($match->refresh()->state)->not->toBe(MatchState::Finished);
});

it('holds RecordMatchResult to the console scope for a brand user', function (): void {
    [$operator] = competitionOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->activateModule('competition', $a);
    $this->activateModule('competition', $b);
    $this->withBrand($b);
    [$competition] = competitionFieldWithRosters(2, ['status' => CompetitionStatus::Running]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $sides = competitionSidesOf($match);
    $this->withBrand($a);
    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());

    expect(fn () => app(ActionDispatcher::class)->dispatch(RecordMatchResult::class, $match, [$sides[1] => 1, $sides[2] => 0], $sides[1], (string) $user->getKey()))
        ->toThrow(ModelNotFoundException::class);
    expect($match->refresh()->state)->not->toBe(MatchState::Finished);
});

it('takes an automatic game-server result over as competition:game-ops', function (): void {
    $brand = $this->withBrand();
    ['match' => $match, 'sides' => $sides] = serverResultMatch($brand);

    $writers = competitionActorsWriting(['competition_matches', 'competition_match_history'], fn () => event(serverResultReported($match, [$sides[1] => 2, $sides[2] => 0], $sides[1])));

    expect($writers)->toBe(['competition:game-ops'])
        ->and($match->refresh()->state)->toBe(MatchState::Finished);
});

it('files a sides_confirm game-server result as competition:game-ops', function (): void {
    $brand = $this->withBrand();
    ['match' => $match, 'sides' => $sides] = serverResultMatch($brand, [], 'sides_confirm');

    $writers = competitionActorsWriting(['match_result_reports', 'competition_match_history'], fn () => event(serverResultReported($match, [$sides[1] => 2, $sides[2] => 0], $sides[1])));

    expect($writers)->toBe(['competition:game-ops'])
        ->and(serverResultPending($match))->not->toBeNull();
});

it('notes an off-mode game-server result as competition:game-ops', function (): void {
    $brand = $this->withBrand();
    ['match' => $match, 'sides' => $sides] = serverResultMatch($brand, [], 'off');

    $writers = competitionActorsWriting(['competition_match_history'], fn () => event(serverResultReported($match, [$sides[1] => 2, $sides[2] => 0], $sides[1])));

    expect($writers)->toBe(['competition:game-ops'])
        ->and(serverResultHistory($match))->toContain(MatchHistoryKind::SessionResult->value);
});

it('records a live session on the timeline as competition:session-live', function (): void {
    $brand = $this->withBrand();
    ['match' => $match] = serverResultMatch($brand);

    $writers = competitionActorsWriting(['competition_match_history'], fn () => event(new MatchSessionLive(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $match->id,
        brandId: $match->brand_id,
        deploymentId: (string) Str::ulid(),
        connectHost: '10.0.0.5',
        connectPort: 27015,
        tvPort: null,
        serverPassword: 'secret',
        startedAt: now()->toIso8601String(),
    )));

    expect($writers)->toBe(['competition:session-live'])
        ->and($match->refresh()->state)->toBe(MatchState::Live)
        ->and(serverResultHistory($match))->toContain(MatchHistoryKind::SessionLive->value);
});

it('records a failed session on the timeline as competition:session-state', function (): void {
    $brand = $this->withBrand();
    ['match' => $match] = serverResultMatch($brand);

    $writers = competitionActorsWriting(['competition_match_history'], fn () => event(new MatchSessionFailed(
        '01JSESSION0000000000000000',
        $match->id,
        $match->brand_id,
        'provisioning_failed',
        now()->toIso8601String(),
    )));

    expect($writers)->toBe(['competition:session-state'])
        ->and(serverResultHistory($match))->toContain(MatchHistoryKind::SessionFailed->value);
});

it('announces an opened signup window from the tick as competition:signup-clock', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $competition = Competition::factory()->create([
        'status' => CompetitionStatus::Published,
        'signup_opens_at' => now()->subHour(),
        'signup_closes_at' => now()->addDay(),
        'signup_opened_at' => null,
    ]);

    $writers = competitionActorsWriting(['competitions'], fn () => $this->artisan('competition:signup-tick')->assertSuccessful());

    expect($writers)->toBe(['competition:signup-clock'])
        ->and($competition->refresh()->signup_opened_at)->not->toBeNull();
});

it('hands an unconfirmed game-server result to the desk as competition:escalate-server-results', function (): void {
    $brand = $this->withBrand();
    ['match' => $match, 'sides' => $sides] = serverResultMatch($brand, [], 'sides_confirm');
    event(serverResultReported($match, [$sides[1] => 2, $sides[2] => 0], $sides[1]));
    $this->travel(11)->minutes();

    $writers = competitionActorsWriting(['match_result_reports'], fn () => $this->artisan('competition:signup-tick')->assertSuccessful());

    expect($writers)->toBe(['competition:escalate-server-results'])
        ->and(serverResultPending($match)?->escalated_at)->not->toBeNull();
});

it('backfills a missing stage plan as competition:backfill-stage-plans', function (): void {
    $this->withBrand();
    $stage = Stage::factory()->create();
    StagePlan::withoutBrandScope()->where('stage_id', $stage->id)->delete();

    $writers = competitionActorsWriting(['competition_stage_plans'], fn () => $this->artisan('competition:board-backfill-plans')->assertSuccessful());

    expect($writers)->toBe(['competition:backfill-stage-plans'])
        ->and(StagePlan::withoutBrandScope()->where('stage_id', $stage->id)->count())->toBe(1);
});

it('closes a due signup from the tick as competition:signup-clock', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $competition = Competition::factory()->create([
        'status' => CompetitionStatus::Published,
        'signup_opens_at' => now()->subDays(2),
        'signup_closes_at' => now()->subMinute(),
        'signup_opened_at' => now()->subDays(2),
    ]);

    $writers = competitionActorsWriting(['competitions'], fn () => $this->artisan('competition:signup-tick')->assertSuccessful());

    expect($writers)->toBe(['competition:signup-clock'])
        ->and($competition->refresh()->status)->toBe(CompetitionStatus::SignupClosed);
});
