<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\CloseLeaderboardStage;
use Konventix\Competition\Actions\ConfirmServerResultAtDesk;
use Konventix\Competition\Actions\CorrectMatchResult;
use Konventix\Competition\Actions\DisputeMatchResult;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\PairNextSwissRound;
use Konventix\Competition\Actions\RecordResultAtDesk;
use Konventix\Competition\Actions\RegenerateBracket;
use Konventix\Competition\Actions\RejectScoreEntry;
use Konventix\Competition\Actions\RejectServerResult;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Actions\ResetStage;
use Konventix\Competition\Actions\ResolveDispute;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Actions\ScheduleRound;
use Konventix\Competition\Actions\SeedStage;
use Konventix\Competition\Actions\SubmitScoreEntry;
use Konventix\Competition\Actions\VerifyScoreEntry;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Data\ScoreEntryData;
use Konventix\Competition\Desk\DeskPowers;
use Konventix\Competition\Desk\TournamentDesk;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Queries\MatchesAdminQuery;
use Konventix\Competition\Queries\ScoreEntriesAdminQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 step 4 for the tournament desk (addendum §5.1, R24, R25, R26):
 * one denial per desk Action, the draw, clock and results through the
 * dispatcher for the Tournament Admin, the dispute's capability following
 * the match state, the row rule on a sibling brand, the two console Queries,
 * and the desk built from `DeskPowers`. The pages stay pinned by
 * TournamentDeskTest, ServerResultDeskTest and the result suites.
 */
it('refuses each desk Action to a person without its capability, audited and logged, and writes nothing', function (): void {
    $this->withBrand();
    [$competition, $field] = competitionFieldWithRosters(4);
    $stage = competitionGeneratedStage($competition);
    $match = competitionMatchAt($stage, 1, 1);
    $board = Stage::factory()->leaderboard()->create(['competition_id' => $competition->id, 'sequence' => 2]);
    $entry = app(SubmitScoreEntry::class)->handle($board, $field[0], new ScoreEntryData(value: 10.0), (string) Str::ulid(), asOrganizer: true);
    $at = now()->addHour();

    foreach ([
        [SeedStage::class, [$stage]],
        [GenerateBracket::class, [$stage]],
        [RegenerateBracket::class, [$stage]],
        [ResetStage::class, [$stage]],
        [ScheduleRound::class, [$stage, null, 1, $at, null]],
        [ScheduleMatch::class, [$match, $at, null]],
        [CloseLeaderboardStage::class, [$board]],
        [PairNextSwissRound::class, [$stage]],
        [RecordResultAtDesk::class, [$match, [1 => 2, 2 => 0], null, (string) Str::ulid()]],
        [ConfirmServerResultAtDesk::class, [$match, (string) Str::ulid(), (string) Str::ulid()]],
        [RejectServerResult::class, [$match, (string) Str::ulid(), (string) Str::ulid(), null]],
        [VerifyScoreEntry::class, [$entry, (string) Str::ulid()]],
        [RejectScoreEntry::class, [$entry, (string) Str::ulid(), 'Nein']],
        [CorrectMatchResult::class, [$match, [], null, null, null]],
        [ResolveDispute::class, [$match, [1 => 2, 2 => 0], null, (string) Str::ulid(), 'Entschieden']],
    ] as [$action, $arguments]) {
        competitionAssertDenied($action, ...$arguments);
    }

    expect($match->refresh()->state)->toBe(MatchState::Pending)
        ->and($match->scheduled_at)->toBeNull()
        ->and($board->refresh()->closed_at)->toBeNull();
});

it('runs the draw, the clock and a desk result through the dispatcher for the Tournament Admin', function (): void {
    [$operator, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule', 'competition.record-results', 'competition.correct-results']);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $this->activateModule('competition', $brand);
    [$competition] = competitionFieldWithRosters(4);
    $stage = Stage::factory()->create(['competition_id' => $competition->id]);
    app(BrandContext::class)->forget();
    competitionConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    $dispatcher->dispatch(SeedStage::class, $stage);
    $dispatcher->dispatch(GenerateBracket::class, $stage->refresh());
    $match = competitionMatchAt($stage, 1, 1);
    $moved = $dispatcher->dispatch(ScheduleRound::class, $stage->refresh(), null, 1, now()->addHour(), (string) $admin->getKey());
    expect($moved)->toBe(2);

    $sides = competitionSidesOf($match);
    $recorded = $dispatcher->dispatch(RecordResultAtDesk::class, $match->refresh(), [1 => 2, 2 => 0], $sides[1], (string) $admin->getKey());
    expect($recorded->state)->toBe(MatchState::Finished);

    $corrected = $dispatcher->dispatch(CorrectMatchResult::class, $match->refresh(), [$sides[1] => 0, $sides[2] => 2], $sides[2], (string) $admin->getKey(), 'Zahlendreher');
    expect($corrected->winner_entrant_id)->toBe($sides[2]);
});

it('asks for correct-results to resolve a dispute against a standing result and record-results before one', function (): void {
    [$operator] = competitionOperator();
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $this->activateModule('competition', $brand);
    [$competition, , $members] = competitionFieldWithRosters(2, ['status' => CompetitionStatus::Running, 'result_submission_mode' => 'participants']);
    $stage = competitionGeneratedStage($competition);
    $match = competitionMatchAt($stage, 1, 1);
    $sides = competitionSidesOf($match);
    $a = Entrant::query()->findOrFail($sides[1]);
    $b = Entrant::query()->findOrFail($sides[2]);
    app(ReportMatchResult::class)->handle($match, $a, new MatchReportData(scores: [1 => 3, 2 => 1]), $members[$a->id]);
    app(DisputeMatchResult::class)->handle($match->refresh(), $b, 'Banned map.', $members[$b->id]);
    app(BrandContext::class)->forget();

    [, $recorder] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results'], $operator);
    [, $corrector] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.correct-results'], $operator);

    competitionConsoleSignIn($operator, $corrector);
    expect(fn () => app(ActionDispatcher::class)->dispatch(ResolveDispute::class, $match->refresh(), [1 => 3, 2 => 1], $a->id, (string) $corrector->getKey(), 'Erlaubt'))
        ->toThrow(AuthorizationDenied::class);

    competitionConsoleSignIn($operator, $recorder);
    $resolved = app(ActionDispatcher::class)->dispatch(ResolveDispute::class, $match->refresh(), [1 => 3, 2 => 1], $a->id, (string) $recorder->getKey(), 'Erlaubt');
    expect($resolved->state)->toBe(MatchState::Finished)
        ->and($resolved->dispute_resolved_at)->not->toBeNull();

    // Disputed again after the result stands: now only the corrector may.
    $this->withBrand($brand);
    app(DisputeMatchResult::class)->handle($match->refresh(), $b, 'Still banned.', $members[$b->id]);
    app(BrandContext::class)->forget();

    expect(fn () => app(ActionDispatcher::class)->dispatch(ResolveDispute::class, $match->refresh(), [1 => 3, 2 => 1], $a->id, (string) $recorder->getKey(), 'Bleibt'))
        ->toThrow(AuthorizationDenied::class);

    competitionConsoleSignIn($operator, $corrector);
    expect(app(ActionDispatcher::class)->dispatch(ResolveDispute::class, $match->refresh(), [1 => 3, 2 => 1], $a->id, (string) $corrector->getKey(), 'Bleibt')->dispute_resolved_at)->not->toBeNull();
});

it('answers a sibling brand\'s match and score entry with not found for a brand user', function (): void {
    [$operator] = competitionOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->activateModule('competition', $a);
    $this->activateModule('competition', $b);
    $this->withBrand($b);
    [$competition, $field] = competitionFieldWithRosters(2);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $board = Stage::factory()->leaderboard()->create(['competition_id' => $competition->id, 'sequence' => 2]);
    $entry = app(SubmitScoreEntry::class)->handle($board, $field[0], new ScoreEntryData(value: 10.0), (string) Str::ulid(), asOrganizer: true);
    app(BrandContext::class)->forget();
    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule', 'competition.record-results']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());

    expect(fn () => app(ActionDispatcher::class)->dispatch(ScheduleMatch::class, $match, now()->addHour(), (string) $user->getKey()))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(ActionDispatcher::class)->dispatch(RejectScoreEntry::class, $entry, (string) $user->getKey(), 'Nein'))->toThrow(ModelNotFoundException::class);

    expect($match->refresh()->scheduled_at)->toBeNull()
        ->and(ScoreEntry::withoutBrandScope()->whereKey($entry->id)->value('rejected_at'))->toBeNull();
});

it('refuses each desk Query to a person without the view capability and narrows to the console scope', function (): void {
    $this->actingAs(User::factory()->create());

    expect(fn () => app(ActionDispatcher::class)->query(MatchesAdminQuery::class, []))->toThrow(AuthorizationDenied::class)
        ->and(fn () => app(ActionDispatcher::class)->query(ScoreEntriesAdminQuery::class, []))->toThrow(AuthorizationDenied::class);

    [$operator] = competitionOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($a);
    [$mine] = competitionFieldWithRosters(2);
    competitionGeneratedStage($mine);
    $this->withBrand($b);
    [$theirs] = competitionFieldWithRosters(2);
    competitionGeneratedStage($theirs);
    app(BrandContext::class)->forget();
    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());

    expect(app(ActionDispatcher::class)->query(MatchesAdminQuery::class, [(string) $a->getKey(), (string) $b->getKey()])->pluck('competition_id')->unique()->values()->all())->toBe([$mine->id]);
});

it('builds the desk from the powers it is handed, and from none without them', function (): void {
    [$operator, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(2);
    competitionGeneratedStage($competition);
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

    $built = app(TournamentDesk::class)->for($competition->refresh(), null, DeskPowers::of(Actor::fromPrincipal($desk)));
    expect($built->powers->recordResults)->toBeTrue()
        ->and($built->powers->correctResults)->toBeFalse()
        ->and($built->powers->chatInbox)->toBeTrue();

    $none = app(TournamentDesk::class)->for($competition->refresh());
    expect($none->powers->recordResults)->toBeFalse()
        ->and($none->powers->chatInbox)->toBeFalse();
});
