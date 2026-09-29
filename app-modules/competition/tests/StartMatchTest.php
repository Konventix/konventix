<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Actions\StartMatch;
use Konventix\Competition\Board\Events\MatchStarted;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Exceptions\IllegalMatchStateTransitionException;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Identity\Models\User;

function startTestHistory(string $matchId): int
{
    return MatchHistoryEntry::withoutBrandScope()
        ->where('competition_match_id', $matchId)
        ->where('kind', MatchHistoryKind::Started->value)
        ->count();
}

it('moves a match with both sides to live, stamps started_at and writes one started row', function (): void {
    $this->withBrand();
    Event::fake([MatchStarted::class]);
    [$competition, , $members] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    $stage = competitionGeneratedStage($competition);
    $match = competitionMatchAt($stage, 1, 1);
    $starter = array_values($members)[0];

    $this->travelTo('2026-11-20 20:00:00');
    $started = app(StartMatch::class)->handle($match, $starter);

    expect($started->state)->toBe(MatchState::Live)
        ->and($started->started_at?->toIso8601String())->toBe('2026-11-20T20:00:00+00:00')
        ->and(startTestHistory($match->id))->toBe(1)
        ->and(MatchHistoryEntry::withoutBrandScope()->where('competition_match_id', $match->id)
            ->where('kind', 'started')->value('actor_user_id'))->toBe($starter);

    Event::assertDispatchedTimes(MatchStarted::class, 1);
});

it('is a no-op the second time: two sides pressing at once is the normal case', function (): void {
    $this->withBrand();
    Event::fake([MatchStarted::class]);
    [$competition] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);

    $this->travelTo('2026-11-20 20:00:00');
    app(StartMatch::class)->handle($match);
    $this->travelTo('2026-11-20 20:03:00');
    $again = app(StartMatch::class)->handle($match->refresh());

    expect($again->started_at?->toIso8601String())->toBe('2026-11-20T20:00:00+00:00')
        ->and(startTestHistory($match->id))->toBe(1);
    Event::assertDispatchedTimes(MatchStarted::class, 1);
});

it('refuses a match the desk has already recorded', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    [$home, $away] = array_values(competitionSidesOf($match));
    app(RecordMatchResult::class)->handle($match, [$home => 1, $away => 0], $home);

    expect(fn () => app(StartMatch::class)->handle($match->refresh()))
        ->toThrow(IllegalMatchStateTransitionException::class);
    expect(startTestHistory($match->id))->toBe(0);
});

it('refuses a bye and a match still waiting for a side', function (): void {
    $this->withBrand();
    // Three entrants in a bracket of four: seed 1 has a bye in round 1, and
    // the final waits for both semi-finals.
    [$competition] = competitionFieldWithRosters(3, ['status' => CompetitionStatus::Running]);
    $stage = competitionGeneratedStage($competition);

    expect(fn () => app(StartMatch::class)->handle(competitionMatchAt($stage, 2, 1)))
        ->toThrow(ResultSubmissionException::class);

    $bye = collect([competitionMatchAt($stage, 1, 1), competitionMatchAt($stage, 1, 2)])
        ->first(fn ($match): bool => count(competitionSidesOf($match)) === 1);

    // Pest's `toThrow(Closure)` reads the closure's parameter type hint to
    // pick the assertion class rather than invoking it as a boolean
    // predicate, so an either/or check needs a manual try/catch here.
    $thrown = null;

    try {
        app(StartMatch::class)->handle($bye->refresh());
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown instanceof ResultSubmissionException || $thrown instanceof IllegalMatchStateTransitionException)->toBeTrue();
});

it('refuses a disputed match', function (): void {
    $this->withBrand();
    [$competition, , $members] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $match->forceFill(['disputed_at' => now()])->save();

    expect(fn () => app(StartMatch::class)->handle($match->refresh()))
        ->toThrow(ResultSubmissionException::class, 'disputed');
});

it('refuses outside signup_closed and running', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $competition->forceFill(['status' => CompetitionStatus::Finished])->save();

    expect(fn () => app(StartMatch::class)->handle($match))
        ->toThrow(CompetitionLifecycleException::class);
});

function startTestUrl(string $path): string
{
    return 'http://admin.tournaments.test/admin'.$path;
}

it('lets the desk start a match with ManageSchedule and refuses without it', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);

    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    $this->actingAs($viewer)->post(startTestUrl("/competition-matches/{$match->id}/start"))->assertForbidden();

    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);
    $this->actingAs($desk)->post(startTestUrl("/competition-matches/{$match->id}/start"))->assertSessionHasNoErrors();

    // `Builder::value()` hydrates a model to read the column, so the cast on
    // `CompetitionMatch::$casts['state']` applies and this reads back the
    // enum, not the raw column string the brief's literal compared against.
    expect(CompetitionMatch::withoutBrandScope()->whereKey($match->id)->value('state'))
        ->toBe(MatchState::Live);
});

/** A real account on an entrant's roster — `writeGuardsTestMember()`'s shape, private to this file. */
function startTestMember(Entrant $entrant): User
{
    $user = User::factory()->create();

    $member = new CompetitionTeamMember([
        'competition_team_id' => $entrant->competition_team_id,
        'user_id' => (string) $user->getKey(),
        'role' => TeamRole::Member,
    ]);
    $member->forceFill(['brand_id' => $entrant->brand_id])->save();

    return $user;
}

it('lets a member of either side start the match from the match page and 404s a stranger', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition] = competitionFieldWithRosters(4, [
        'status' => CompetitionStatus::Running,
        'event_id' => competitionPublicEvent($brand->getKey()),
    ]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $side = Entrant::query()->findOrFail(array_values(competitionSidesOf($match))[0]);
    $member = startTestMember($side);
    $stranger = User::factory()->create();

    $this->actingAs($stranger)
        ->post("/tournaments/{$competition->id}/matches/{$match->id}/start")
        ->assertNotFound();

    $this->actingAs($member)
        ->post("/tournaments/{$competition->id}/matches/{$match->id}/start")
        ->assertSessionHasNoErrors();

    expect($match->refresh()->state)->toBe(MatchState::Live);
});

it('answers a stale participant page with its own message, not the generic "tournament is over" one', function (): void {
    // Final review M4: `notPlaying()` fires for any status outside
    // SignupClosed/Running, including one still `Published` (signup
    // reopened under a stale page) — the generic sentence `over()` falls
    // back to would tell them the wrong thing.
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition] = competitionFieldWithRosters(4, [
        'status' => CompetitionStatus::Running,
        'event_id' => competitionPublicEvent($brand->getKey()),
    ]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $side = Entrant::query()->findOrFail(array_values(competitionSidesOf($match))[0]);
    $member = startTestMember($side);

    $competition->forceFill(['status' => CompetitionStatus::Published])->save();

    $this->actingAs($member)
        ->post("/tournaments/{$competition->id}/matches/{$match->id}/start")
        ->assertSessionHasErrors(['result' => 'No match can be started in this tournament right now.']);
});
